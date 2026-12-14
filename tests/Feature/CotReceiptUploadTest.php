<?php

namespace Tests\Feature;

use App\Models\AccAssetRegister;
use App\Models\AccBank;
use App\Models\AccCsvFile;
use App\Models\AccCsvTransaction;
use App\Models\AccTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/** Accounts › storage › Upload CSV with COT Receipts Upload: a Capital On Tap CSV and its receipts ZIP. */
class CotReceiptUploadTest extends TestCase
{
    use DatabaseTransactions;

    private const HEADER = 'Clearance Date,Authorisation Date,Description,Amount,Original Amount,Original Currency,Merchant Name,Card Ending,Cardholder Name,Card Name,Transaction Type,Category,Has Receipts,Note';

    private User $user;
    private AccBank $bank;
    private array $temp = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('s3');
        $this->user = User::findOrFail(1);
        $this->actingAs($this->user);
        $this->bank = AccBank::create(['bank_name' => 'COT test', 'status' => 1, 'audit_status' => 1, 'opening_balance' => 0, 'opening_date' => '2031-01-01', 'created_by' => 1]);
    }

    protected function tearDown(): void
    {
        array_map(fn ($path) => @unlink($path), $this->temp);
        parent::tearDown();
    }

    private function line(string $date, string $amount, string $merchant, string $card = '4815', string $receipt = 'Yes', ?string $description = null): string
    {
        return implode(',', [$date, $date, $description ?? "$merchant - London", $amount, $amount, ' GBP', $merchant, $card, 'A Person', '', 'Online', 'General', $receipt, '']);
    }

    private function csv(array $lines, string $header = self::HEADER): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('cot '.Str::random(8).'.csv', $header."\n".implode("\n", $lines)."\n");
    }

    private function jpg(): string
    {
        $image = imagecreatetruecolor(40, 60);
        imagefill($image, 0, 0, imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        ob_start();
        imagejpeg($image);

        return ob_get_clean();
    }

    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cot').'.zip';
        $this->temp[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    /** Send a file the way the page does, in pieces. */
    private function send(string $path, string $name = 'Receipts.zip', int $size = 700): string
    {
        $token = (string) Str::uuid();
        foreach (str_split(file_get_contents($path), $size) as $n => $bytes) {
            $this->post(route('accounts.csv.receipts.piece'), ['token' => $token, 'index' => 0, 'name' => $name, 'offset' => $n * $size, 'piece' => UploadedFile::fake()->createWithContent('piece', $bytes)])
                ->assertOk()->assertJson(['have' => min(($n + 1) * $size, filesize($path))]);
        }

        return $token;
    }

    private function submit(UploadedFile $csv, string $token)
    {
        return $this->post(route('accounts.csv.store'), ['acc_bank_id' => $this->bank->id, 'csv_doc' => $csv, 'has_cto_receipts' => 1, 'receipt_upload' => $token]);
    }

    private function rows()
    {
        return AccCsvTransaction::where('acc_csv_file_id', AccCsvFile::where('acc_bank_id', $this->bank->id)->value('id'))->orderBy('id')->get();
    }

    public function test_receipts_are_matched_on_date_amount_and_card_and_never_guessed(): void
    {
        $token = $this->send($this->zip([
            'Receipts/' => '',
            'Receipts/08-07-2031T070252 - CRVAMAZON.CO.UK - £41.47 - Card 4815.pdf' => "%PDF-1.4\n%%EOF",
            'Receipts/09-07-2031T070252 - AGA PRINT LTD - £1,072.40 - Card 4815.jpg' => $this->jpg(),
            'Receipts/09-07-2031T080000 - NOTES CAFE - £3.00 - Card 4815.txt' => 'Coffee 3.00',
            'Receipts/10-07-2031T080000 - Costco Wholesale #113 - £5.00 - Card 8421.jpg' => $this->jpg(),
            'Receipts/11-07-2031T080000 - FAKE - £9.00 - Card 4815.jpg' => '<script>alert(1)</script>',
            'Receipts/notes.docx' => 'x',
            '__MACOSX/Receipts/._09-07-2031T070252 - AGA PRINT LTD - £1,072.40 - Card 4815.jpg' => 'junk',
        ]));
        $this->submit($this->csv([
            $this->line('08/07/2031', '4.95', 'Lidl GB'),           // same day, another amount: the old code gave it Amazon's
            $this->line('09/07/2031', '1072.40', 'AGA PRINT LTD'),
            $this->line('09/07/2031', '3.00', 'NOTES CAFE'),
            $this->line('10/07/2031', '5.00', 'Costco Wholesale #113', '8421'),
            $this->line('11/07/2031', '9.00', 'FAKE'),
            $this->line('12/07/2031', '7.00', 'No receipt', '4815', 'No'),
        ]), $token)->assertSessionMissing('csv_error')->assertRedirect();

        [$lidl, $aga, $notes, $costco, $fake, $none] = $this->rows()->all();
        $this->assertNull($lidl->cto_receipt_name);
        $this->assertEquals(1, $lidl->cto_receipt_error);
        $this->assertStringEndsWith('AGA PRINT LTD - £1,072.40 - Card 4815.jpg', $aga->cto_receipt_name);
        $this->assertStringEndsWith('.txt', $notes->cto_receipt_name);
        $this->assertStringNotContainsString('#', $costco->cto_receipt_name);
        $this->assertNull($fake->cto_receipt_name, 'a page named .jpg is refused');
        $this->assertEquals(0, $none->has_receipts);
        Storage::disk('local')->assertExists('public/receipts/'.$aga->cto_receipt_name);

        $summary = session('cot_summary');
        $this->assertSame([3, 5], [$summary['attached'], $summary['expected']]);
        $this->assertSame(['08-07-2031T070252 - CRVAMAZON.CO.UK - £41.47 - Card 4815.pdf'], $summary['unused']);
        $this->assertSame(['notes.docx'], $summary['ignored']);
        $this->assertSame([], glob(storage_path('app/cot-receipt-uploads/*'.$token)), 'the upload is cleared away');

        $this->get(route('accounts.csv.transactions', [$this->bank->id, $aga->acc_csv_file_id]))->assertOk()->assertSee('3 of 5 receipts attached');
    }

    public function test_parts_become_one_pdf_and_identical_purchases_each_get_the_one_file(): void
    {
        $token = $this->send($this->zip([
            '09-10-2031T073556 - CAKE BOX - £29.99 - Card 1437 - 2 of 2.jpg' => $this->jpg(),
            '09-10-2031T073556 - CAKE BOX - £29.99 - Card 1437 - 1 of 2.jpg' => $this->jpg(),
            '17-07-2031T064600 - BONDOR BAZAR - £3.80 - Card 8421.jpg' => $this->jpg(),
        ]));
        $this->submit($this->csv([
            $this->line('09/10/2031', '29.99', 'CAKE BOX', '1437'),
            $this->line('17/07/2031', '3.80', 'BONDOR BAZAR', '8421'),
            $this->line('17/07/2031', '3.80', 'BONDOR BAZAR', '8421'),
        ]), $token);

        [$cake, $one, $two] = $this->rows()->all();
        $this->assertStringEndsWith('CAKE BOX - £29.99 - Card 1437.pdf', $cake->cto_receipt_name);
        $pdf = Storage::disk('local')->get('public/receipts/'.$cake->cto_receipt_name);
        $this->assertSame(2, preg_match_all('#/Type /Page\b#', $pdf));
        $this->assertNotSame($one->cto_receipt_name, $two->cto_receipt_name);
        Storage::disk('local')->assertExists(['public/receipts/'.$one->cto_receipt_name, 'public/receipts/'.$two->cto_receipt_name]);
        $this->assertCount(1, session('cot_summary')['shared']);
    }

    public function test_two_receipts_for_one_row_are_left_for_a_person(): void
    {
        $token = $this->send($this->zip([
            '17-07-2031T064600 - ICELAND - £3.80 - Card 8421.jpg' => $this->jpg(),
            '17-07-2031T074600 - ICELAND - £3.80 - Card 8421.jpg' => $this->jpg(),
        ]));
        $this->submit($this->csv([$this->line('17/07/2031', '3.80', 'ICELAND', '8421')]), $token);

        $this->assertNull($this->rows()[0]->cto_receipt_name);
        $this->assertCount(2, session('cot_summary')['unused']);
    }

    public function test_money_in_is_a_refund_or_a_transfer_and_a_recorded_payment_is_not_doubled(): void
    {
        AccTransaction::create(['transaction_code' => 'TC99999991', 'transaction_date' => strtotime('2031-10-30'), 'transaction_date_2' => '2031-10-30', 'acc_bank_id' => $this->bank->id, 'transaction_type' => 2, 'flow' => 0, 'detail' => 'CAPITAL ON TAP', 'transaction_amount' => 6376.79, 'audit_status' => 1, 'created_by' => 1]);
        $token = $this->send($this->zip(['09-07-2031T070252 - AGA - £72.40 - Card 4815.jpg' => $this->jpg()]));
        $this->submit($this->csv([
            $this->line('09/07/2031', '72.40', 'AGA'),
            $this->line('07/11/2031', '-304.14', 'CRV*AMAZON.CO.UK', '4815', 'No'),
            $this->line('30/10/2031', '-6376.79', '', '', 'No', 'Payment made (Direct Debit)'),
            $this->line('30/11/2031', '-500.00', '', '', 'No', 'Payment made (Direct Debit)'),
        ]), $token);

        $this->assertSame([[1, 1, 72.4], [1, 0, 304.14], [2, 0, 500.0]], $this->rows()->map(fn ($r) => [(int) $r->transaction_type, (int) $r->flow, (float) $r->amount])->all());
        $this->assertSame('Payment made (Direct Debit)', $this->rows()[2]->description);
        $this->assertSame(['TC99999991'], session('cot_summary')['recorded']);
    }

    public function test_saving_a_row_moves_its_receipt_to_s3_with_its_own_type(): void
    {
        $token = $this->send($this->zip(['09-07-2031T070252 - AGA - £72.40 - Card 4815.jpg' => $this->jpg()]));
        $this->submit($this->csv([$this->line('09/07/2031', '72.40', 'AGA')]), $token);
        $row = $this->rows()[0];

        $this->post(route('accounts.csv.update'), ['acc_csv_file_id' => $row->acc_csv_file_id, 'acc_csv_transaction_id' => $row->id, 'expense' => '72.40', 'transdate' => '09-07-2031', 'detail' => 'AGA', 'transactiontype' => 1])->assertOk();

        $saved = AccTransaction::where('acc_bank_id', $this->bank->id)->latest('id')->first();
        $this->assertSame($saved->transaction_code.'.jpg', $saved->transaction_doc_name);
        Storage::disk('s3')->assertExists('public/transactions/'.$saved->transaction_doc_name);
        $this->assertSame([], Storage::disk('local')->allFiles('public/receipts'));
        $this->assertSame([], Storage::disk('local')->directories('public/receipts'));
    }

    public function test_save_all_saves_expenses_and_refunds_and_an_uploaded_document_replaces_the_receipt(): void
    {
        $token = $this->send($this->zip([
            '09-07-2031T070252 - AGA - £72.40 - Card 4815.jpg' => $this->jpg(),
            '10-07-2031T070252 - LIDL - £4.95 - Card 4815.pdf' => "%PDF-1.4\n%%EOF",
        ]));
        $this->submit($this->csv([
            $this->line('09/07/2031', '72.40', 'AGA'),
            $this->line('10/07/2031', '4.95', 'LIDL'),
            $this->line('11/07/2031', '-30.00', 'PAXTON', '4815', 'No'),
            $this->line('12/07/2031', '8.00', 'LATER', '4815', 'No'),
        ]), $token);
        [$aga, $lidl, $refund, $later] = $this->rows()->all();

        $data = fn ($row, array $extra) => $extra + ['acc_csv_file_id' => $row->acc_csv_file_id, 'acc_csv_transaction_id' => $row->id, 'transdate' => date('d-m-Y', strtotime($row->trans_date)), 'detail' => $row->description, 'transactiontype' => 1, 'expcategory' => 1, 'auditstatus' => 1];
        $this->post(route('accounts.csv.update.bulk'), ['rows' => [
            $data($aga, ['expense' => '72.40', 'income' => '', 'isassets' => 1]),
            $data($lidl, ['expense' => '4.95', 'income' => '', 'document' => UploadedFile::fake()->createWithContent('mine.png', 'x')]),
            $data($refund, ['expense' => '', 'income' => '30.00', 'isassets' => 0]),
        ]])->assertOk()->assertJson(['redirect' => 'NONE']);

        $saved = AccTransaction::where('acc_bank_id', $this->bank->id)->orderBy('id')->get();
        $this->assertSame([['AGA', 1, 1, 72.4], ['LIDL', 1, 1, 4.95], ['PAXTON', 1, 0, 30.0]], $saved->map(fn ($t) => [$t->detail, (int) $t->transaction_type, (int) $t->flow, (float) $t->transaction_amount])->all());
        $this->assertSame([$saved[0]->transaction_code.'.jpg', $saved[1]->transaction_code.'.png', null], $saved->pluck('transaction_doc_name')->all());
        $this->assertSame([$saved[0]->id], AccAssetRegister::whereIn('acc_transaction_id', $saved->pluck('id'))->pluck('acc_transaction_id')->all(), 'only the ticked row is an asset');
        Storage::disk('s3')->assertExists(['public/transactions/'.$saved[0]->transaction_doc_name, 'public/transactions/'.$saved[1]->transaction_doc_name]);
        $this->assertSame([$later->id], $this->rows()->pluck('id')->all(), 'a row without a category stays');
        $this->assertSame([], Storage::disk('local')->allFiles('public/receipts'));

        // The same row sent again is refused, never saved twice.
        $this->post(route('accounts.csv.update.bulk'), ['rows' => [$data($aga, ['expense' => '72.40'])]])->assertStatus(500);
        $this->assertSame(3, AccTransaction::where('acc_bank_id', $this->bank->id)->count());

        $this->post(route('accounts.csv.update.bulk'), ['rows' => [$data($later, ['expense' => '8.00'])]])->assertJson(['redirect' => route('accounts.storage', $this->bank->id)]);
        $this->assertSame(0, AccCsvFile::where('acc_bank_id', $this->bank->id)->count());
    }

    public function test_the_csv_is_checked_before_the_receipts_are_sent(): void
    {
        $this->postJson(route('accounts.csv.check'), ['csv_doc' => $this->csv([$this->line('09/07/2031', '1', 'A')])])->assertOk()->assertJson(['rows' => 1]);
        $this->postJson(route('accounts.csv.check'), ['csv_doc' => $this->csv(['01/01/2031,x,y,1'], 'Date,Type,Description,Value')])->assertStatus(422)->assertJsonFragment(['message' => 'That is not a Capital On Tap transactions CSV ("Clearance Date" is missing). Export it again, or turn COT Receipts Upload off for a bank statement.']);
    }

    public function test_a_lost_answer_carries_on_and_bad_pieces_are_refused(): void
    {
        $token = (string) Str::uuid();
        $piece = fn ($offset, $bytes, $extra = []) => $this->postJson(route('accounts.csv.receipts.piece'), $extra + ['token' => $token, 'index' => 0, 'name' => 'a.zip', 'offset' => $offset, 'piece' => UploadedFile::fake()->createWithContent('piece', $bytes)]);
        $piece(0, 'abc')->assertJson(['have' => 3]);
        $piece(0, 'abc')->assertJson(['have' => 3]); // sent again: not added twice
        $piece(3, 'de')->assertJson(['have' => 5]);
        $piece(0, 'x', ['name' => 'shell.php'])->assertStatus(422);
        $piece(0, 'x', ['token' => '../../public'])->assertStatus(422);

        $this->submit($this->csv([$this->line('09/07/2031', '1', 'A')]), $token)->assertSessionHas('csv_error');
        $this->assertSame(0, AccCsvFile::where('acc_bank_id', $this->bank->id)->count());
    }

    public function test_a_bank_statement_without_receipts_is_read_as_before(): void
    {
        $this->post(route('accounts.csv.store'), ['acc_bank_id' => $this->bank->id, 'csv_doc' => $this->csv(['07/11/2031,x,Card payment,-12.50', '07/12/2031,x,Fee income,20'], 'Date,Type,Description,Value')])->assertSessionMissing('csv_error');
        $this->assertSame([[1, 1, 12.5, 'Card payment'], [0, 0, 20.0, 'Fee income']], $this->rows()->map(fn ($r) => [(int) $r->transaction_type, (int) $r->flow, (float) $r->amount, $r->description])->all());
    }
}
