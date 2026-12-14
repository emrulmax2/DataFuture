<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Http\Requests\AccCsvUploadRequest;
use App\Models\AccAssetRegister;
use App\Models\AccBank;
use App\Models\AccCategory;
use App\Models\AccCsvFile;
use App\Models\AccCsvTransaction;
use App\Models\AccTransaction;
use App\Services\Accounts\CotReceiptException;
use App\Services\Accounts\CotReceipts;
use App\Services\Accounts\CotReceiptUpload;
use App\Services\Accounts\CotStatement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AccCsvTransactionController extends Controller
{
    public function index($bank, $id = 0){
        $audit_status = (auth()->user()->remote_access && isset(auth()->user()->priv()['access_account_type']) && auth()->user()->priv()['access_account_type'] == 3 ? ['1'] : ['0', '1']);
        if($id > 0):
            $file = AccCsvFile::find($id);
        else:
            $file = AccCsvFile::where('acc_bank_id', $bank)->get()->first();
        endif;
        return view('pages.accounts.storage.csv.index', [
            'title' => 'Accounts Storage - London Churchill College',
            'breadcrumbs' => [
                ['label' => 'Accounts Summary', 'href' => route('accounts')],
                ['label' => 'Storage', 'href' => 'javascript:void(0);']
            ],
            //'banks' => AccBank::where('status', 1)->orderBy('bank_name', 'ASC')->get(),
            'banks' => AccBank::where('status', 1)->whereIn('audit_status', $audit_status)->orderBy('bank_name', 'ASC')->get(),
            'bank' => AccBank::find($bank),
            'csv_file_id' => $id,
            'csv_file' => $file,
            'csv_files' => AccCsvFile::where('acc_bank_id', $bank)->orderBy('id', 'DESC')->get(),
            'csv_transactions' => AccCsvTransaction::with('files')->where('acc_csv_file_id', $file->id)->orderBy('id', 'ASC')->get(),
            'inCategories' => $this->catTreeInc(),
            'outCategories' => $this->catTreeExp(),
            'openedAssets' => AccAssetRegister::where('active', 1)->get()->count(),
        ]);
    }
    
    public function csvStore(AccCsvUploadRequest $request){
        $acc_bank_id = $request->acc_bank_id;
        $csv_doc = $request->file('csv_doc');
        $csvFileName = $this->csvFileName($csv_doc);
        $back = redirect('/accounts/storage/transactions/'.$acc_bank_id);

        if($request->boolean('has_cto_receipts')):
            return $this->storeCotStatement($request, $csvFileName) ?? $back;
        endif;

        if($this->csvExists($csvFileName)):
            Session::flash('csv_error', '<strong>'.e($csvFileName).'</strong> file aready exist in the system.');
            return $back;
        endif;

        $csvData = [];
        $theCSVFile = fopen($csv_doc->getPathname(), 'r');
        while (($line = fgetcsv($theCSVFile)) !== FALSE) {
            $csvData[] = $line;
        }
        fclose($theCSVFile);

        if(empty($csvData)):
            Session::flash('csv_error', '<strong>'.e($csvFileName).'</strong> does not have any transactions. Please upload a valid file.');
            return $back;
        endif;

        $accCsvFile = AccCsvFile::create([
            'acc_bank_id' => $acc_bank_id,
            'name' => $csvFileName,
            'has_cto_receipts' => 0,
            'created_by' => auth()->user()->id,
        ]);

        foreach(array_slice($csvData, 1) as $row):
            $transaction_type = (isset($row[3]) && $row[3] >= 0 ? 0 : 1);
            AccCsvTransaction::create([
                'acc_csv_file_id' => $accCsvFile->id,
                'trans_date' => (isset($row[0]) && !empty($row[0]) ? date('Y-m-d', strtotime($row[0])) : null),
                'description' => (isset($row[2]) && !empty($row[2]) ? trim(str_replace(array('\\', "\0", "\n", "\r", "'", '"', "\x1a"), array(' ', ' ', ' ', ' ', "\\'", '\\"', ' '), $row[2])) : null),
                'amount' => (isset($row[3]) && !empty($row[3]) ? str_replace('-', '', $row[3]) : '0.00'),
                'transaction_type' => $transaction_type,
                'flow' => $transaction_type,
                'has_receipts' => false,
                'created_by' => auth()->user()->id,
            ]);
        endforeach;

        return redirect('accounts/csv/transactions/'.$acc_bank_id.'/'.$accCsvFile->id);
    }

    /** Asked before the receipts are sent, so a CSV that cannot be used does not cost a long upload first. */
    public function csvCheck(AccCsvUploadRequest $request){
        $csvFileName = $this->csvFileName($request->file('csv_doc'));
        if($this->csvExists($csvFileName)):
            return response()->json(['message' => $csvFileName.' is already in the system.'], 422);
        endif;

        try {
            $rows = CotStatement::rows($request->file('csv_doc')->getPathname());
        } catch (CotReceiptException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $rows ? response()->json(['rows' => count($rows)]) : response()->json(['message' => $csvFileName.' does not have any transactions.'], 422);
    }

    /** One piece of one receipts file (CotReceiptUpload). */
    public function receiptsPiece(Request $request){
        $request->validate([
            'token' => 'required|uuid',
            'index' => 'required|integer|min:0|max:'.(CotReceiptUpload::MAX_FILES - 1),
            'name' => ['required', 'string', 'max:255', function ($attribute, $value, $fail) {
                if(!in_array(strtolower(pathinfo($value, PATHINFO_EXTENSION)), CotReceiptUpload::EXTENSIONS, true)):
                    $fail('Receipts must be a .zip, or PDF, JPG, PNG or TXT files.');
                endif;
            }],
            'offset' => 'required|integer|min:0',
            'piece' => 'required|file|max:6144',
        ]);

        try {
            $have = (new CotReceiptUpload(auth()->id()))->append(strtolower($request->token), (int) $request->index, $request->name, (int) $request->offset, $request->file('piece')->getPathname());
        } catch (CotReceiptException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['have' => $have]);
    }

    /** A Capital On Tap CSV with its receipts. Null when it could not be taken; the reason is flashed. */
    private function storeCotStatement(AccCsvUploadRequest $request, string $csvFileName){
        set_time_limit(900);
        $bankId = (int) $request->acc_bank_id;
        $token = strtolower($request->receipt_upload ?: (string) Str::uuid());
        $upload = new CotReceiptUpload(auth()->id());
        $receipts = null;

        try {
            if($this->csvExists($csvFileName)):
                throw new CotReceiptException($csvFileName.' is already in the system.');
            endif;

            $rows = CotStatement::rows($request->file('csv_doc')->getPathname());
            $receipts = new CotReceipts($upload->workDir($token));
            foreach($upload->files($token) as $file):
                $receipts->add($file['name'], $file['path']);
            endforeach;
            // Without JavaScript the files come with the form itself.
            foreach($request->file('cto_receipts', []) as $file):
                $receipts->add($file->getClientOriginalName(), $file->getPathname());
            endforeach;
            if($receipts->count() == 0):
                throw new CotReceiptException('No Capital On Tap receipts were found in the files you chose. Choose the receipts .zip from the export.');
            endif;

            $recorded = CotStatement::recorded($rows, $bankId);
            $rows = array_diff_key($rows, $recorded);
            if(!$rows):
                throw new CotReceiptException($csvFileName.' has no transactions that are not in the accounts already.');
            endif;

            $expecting = array_filter($rows, fn ($row) => $row['has_receipt']);
            $match = $receipts->match($expecting);

            [$accCsvFile, $saved] = DB::transaction(function () use ($bankId, $csvFileName, $rows) {
                $accCsvFile = AccCsvFile::create(['acc_bank_id' => $bankId, 'name' => $csvFileName, 'has_cto_receipts' => 1, 'created_by' => auth()->id()]);
                $saved = [];
                foreach($rows as $i => $row):
                    $saved[$i] = AccCsvTransaction::create([
                        'acc_csv_file_id' => $accCsvFile->id,
                        'trans_date' => $row['date'],
                        'description' => $row['merchant'] ?: null,
                        'amount' => $row['amount'],
                        'transaction_type' => $row['type'],
                        'flow' => $row['flow'],
                        'has_receipts' => $row['has_receipt'],
                        'cto_receipt_error' => $row['has_receipt'] ? 1 : null,
                        'created_by' => auth()->id(),
                    ]);
                endforeach;

                return [$accCsvFile, $saved];
            });

            // Every row waits as "missing" until its receipt is safely stored.
            $folder = CotReceipts::folder($accCsvFile->id);
            $attached = 0;
            foreach($match['matched'] as $i => $key):
                // A row sharing a receipt gets its own copy: saving a row moves its file out.
                $copy = array_search($i, $match['shared'], true);
                $name = $receipts->store($key, $folder, $copy === false ? '' : ' (copy '.($copy + 1).')');
                if($name):
                    $saved[$i]->update(['cto_receipt_name' => $name, 'cto_receipt_error' => null]);
                    $attached++;
                endif;
            endforeach;

            $line = fn ($i) => date('d/m/Y', strtotime((string) $rows[$i]['date'])).' · '.$rows[$i]['merchant'].' · £'.number_format($rows[$i]['amount'], 2);
            $missing = array_filter(array_keys($expecting), fn ($i) => empty($saved[$i]->cto_receipt_name));
            Session::flash('cot_summary', [
                'attached' => $attached,
                'expected' => count($expecting),
                'missing' => array_values(array_map($line, $missing)),
                'shared' => array_values(array_map($line, $match['shared'])),
                'unused' => $match['unused'],
                'ignored' => $receipts->ignored,
                'recorded' => array_values($recorded),
            ]);

            return redirect('accounts/csv/transactions/'.$bankId.'/'.$accCsvFile->id);
        } catch (CotReceiptException $e) {
            Session::flash('csv_error', e($e->getMessage()));

            return null;
        } finally {
            $receipts?->close();
            $upload->delete($token);
        }
    }

    private function csvFileName($csv_doc): string
    {
        return str_replace(' ', '_', $csv_doc->getClientOriginalName());
    }

    private function csvExists(string $name): bool
    {
        return AccCsvFile::where('name', $name)->exists();
    }

    /**
     * Move a row's Capital On Tap receipt to the saved transaction. The local copy goes only once S3 has the file.
     */
    private function attachCotReceipt(AccTransaction $transaction, string $transactionCode, ?string $receiptName): void
    {
        $localPath = 'public/receipts/'.$receiptName;
        if(empty($receiptName) || !Storage::disk('local')->exists($localPath)):
            return;
        endif;

        $documentName = $transactionCode.'.'.strtolower(pathinfo($receiptName, PATHINFO_EXTENSION));
        if(Storage::disk('s3')->put('public/transactions/'.$documentName, Storage::disk('local')->get($localPath))):
            CotReceipts::forget($receiptName);
            AccTransaction::where('id', $transaction->id)->update(['transaction_doc_name' => $documentName]);
        else:
            Log::error('Capital On Tap receipt could not be stored', ['transaction' => $transactionCode, 'receipt' => $localPath]);
        endif;
    }

    public function catTreeInc($id = 0, $type = 0){
        static $categs = array ();
        static $level = 0;
        $level ++;

        $categories = AccCategory::where('trans_type', $type)->where('parent_id', $id)->orderBy('category_name', 'ASC')->get();

        if($categories):
            foreach ($categories as $cat):
                $categs[$cat['id']]['category_name'] = str_repeat('|&nbsp;&nbsp;&nbsp;', $level-1) . '|__'. $cat['category_name'];
                $categs[$cat['id']]['id'] = $cat['id'];
                $categs[$cat['id']]['status'] = $cat['status'];
                $categs[$cat['id']]['disabled'] = (isset($cat->activechildrens) && $cat->activechildrens->count() > 0 ? 1 : 0);
    
                $this->catTreeInc($cat['id'], $type);
            endforeach;
        endif;

        $level --;
        return $categs;
    }

    public function catTreeExp($id = 0, $type = 1){
        static $categs = array ();
        static $level = 0;
        $level ++;

        $categories = AccCategory::where('trans_type', $type)->where('parent_id', $id)->orderBy('category_name', 'ASC')->get();

        if($categories):
            foreach ($categories as $cat):
                $categs[$cat['id']]['category_name'] = str_repeat('|&nbsp;&nbsp;&nbsp;', $level-1) . '|__'. $cat['category_name'];
                $categs[$cat['id']]['id'] = $cat['id'];
                $categs[$cat['id']]['status'] = $cat['status'];
                $categs[$cat['id']]['disabled'] = (isset($cat->activechildrens) && $cat->activechildrens->count() > 0 ? 1 : 0);
    
                $this->catTreeExp($cat['id'], $type);
            endforeach;
        endif;

        $level --;
        return $categs;
    }

    public function csvUpdate(Request $request){
        $fileid = $request->acc_csv_file_id;
        $csvFile = AccCsvFile::find($fileid);
        $csvFileStorage = $csvFile->acc_bank_id;

        $transid = $request->acc_csv_transaction_id;
        $csvTrans = AccCsvTransaction::find($transid);
        $has_receipts = (isset($csvTrans->has_receipts) && $csvTrans->has_receipts == 1 ? true : false);
        $cto_receipt_name = (isset($csvTrans->cto_receipt_name) && !empty($csvTrans->cto_receipt_name) ? $csvTrans->cto_receipt_name : false);

        $expense = (isset($request->expense) && $request->expense > 0 ? $request->expense : 0);
        $income = (isset($request->income) && $request->income > 0 ? $request->income : 0);

        $flow = (!empty($expense) && $expense > 0 ? 1 : 0);
        $transaction_amount = ($flow == 1 ? $expense : $income);

        $transaction_date = (isset($request->transdate) && !empty($request->transdate) ? date('Y-m-d', strtotime($request->transdate)) : date('Y-m-d'));
        $invoice_no = (isset($request->invoiceno) && !empty($request->invoiceno) ? $request->invoiceno : null);
        $invoice_date = (isset($request->invoicedate) && !empty($request->invoicedate) ? date('Y-m-d', strtotime($request->invoicedate)) : null);
        $detail = (isset($request->detail) && !empty($request->detail) ? $request->detail : null);
        $description = (isset($request->description) && !empty($request->description) ? $request->description : null);
        $acc_category_id_in = (isset($request->inccategory) && $request->inccategory > 0 ? $request->inccategory : null);
        $acc_category_id_out = (isset($request->expcategory) && $request->expcategory > 0 ? $request->expcategory : null);
        $transfer_bank_id = (isset($request->transstorage) && $request->transstorage > 0 ? $request->transstorage : null);
        $audit_status = (isset($request->auditstatus) && $request->auditstatus > 0 ? $request->auditstatus : 0);
        $trans_type = (isset($request->transactiontype) && $request->transactiontype > 0 ? $request->transactiontype : 0);

        $lastRow = AccTransaction::orderBy('id', 'DESC')->get()->first();
        $transaction_code = (isset($lastRow->transaction_code)) ? str_replace('TC', '', $lastRow->transaction_code) : '00000';
        $transaction_code = 'TC'.($transaction_code + 1);

        $transfer_type = ($csvTrans->transactiontype > 0 ? 1 : 0);

        $data = [];
        $data['transaction_code'] = $transaction_code;
        $data['transaction_date'] = strtotime($transaction_date);
        $data['transaction_date_2'] = $transaction_date;
        $data['invoice_no'] = $invoice_no;
        $data['invoice_date'] = $invoice_date;
        $data['acc_category_id'] = ($trans_type == 1 ? $acc_category_id_out : ($trans_type == 0 ? $acc_category_id_in : null));
        $data['acc_bank_id'] = $csvFile->acc_bank_id;
        $data['transaction_type'] = $trans_type;
        $data['flow'] = $flow;
        $data['detail'] = $detail;
        $data['description'] = $description;
        $data['transaction_amount'] = $transaction_amount;
        $data['audit_status'] = $audit_status;
        if($trans_type == 2):
            $data['transfer_bank_id'] = $transfer_bank_id;
        endif;
        $data['created_by'] = auth()->user()->id;

        $transaction = AccTransaction::create($data);
        $docURL = null;
        $documentName = null;
        if($request->hasFile('document')):
            $document = $request->file('document');
            $documentName = $transaction_code.'.'.$document->getClientOriginalExtension();
            $path = $document->storeAs('public/transactions', $documentName, 's3');
            //$docURL = Storage::disk('s3')->url($path);

            $userUpdate = AccTransaction::where('id', $transaction->id)->update([
                'transaction_doc_name' => $documentName,
            ]);
            // The uploaded document takes the matched receipt's place.
            if($path && $cto_receipt_name):
                CotReceipts::forget($cto_receipt_name);
            endif;
        elseif(isset($csvFile->has_cto_receipts) && $csvFile->has_cto_receipts == 1 && $has_receipts && !empty($cto_receipt_name)):
            $this->attachCotReceipt($transaction, $transaction_code, $cto_receipt_name);
        endif;

        $redirect = 'NONE';
        if($transaction->id):
            if($trans_type == 2):
                $lastRow = AccTransaction::orderBy('id', 'DESC')->get()->first();
                $transaction_code = (isset($lastRow->transaction_code)) ? str_replace('TC', '', $lastRow->transaction_code) : '00000';
                $transaction_code = 'TC'.($transaction_code + 1);

                unset($data['transaction_code']);
                $data['transaction_code'] = $transaction_code;
                unset($data['acc_bank_id']);
                $data['acc_bank_id'] = $transfer_bank_id;
                $data['transfer_id'] = $transaction->id;
                unset($data['flow']);
                $data['flow'] = ($flow == 1 ? 0 : 1);
                unset($data['transfer_bank_id']);
                $data['transfer_bank_id'] = $csvFile->acc_bank_id;
                unset($data['transaction_amount']);
                $data['transaction_amount'] = $transaction_amount;
                $data['transaction_doc_name'] = $documentName;
                //$data['transaction_doc_url'] = $docURL;

                $trnfTrans = AccTransaction::create($data);
            endif;

            AccCsvTransaction::where('id', $transid)->forceDelete();
            $transactionCount = AccCsvTransaction::where('acc_csv_file_id', $fileid)->get()->count();
            if($transactionCount == 0):
                AccCsvFile::where('id', $fileid)->forceDelete();
                $redirect = route('accounts.storage', $csvFileStorage);
            endif;
        endif;

        if($transaction->id && isset($request->isassets) && $request->isassets == 1):
            AccAssetRegister::create([
                'acc_transaction_id' => $transaction->id,
                'description' => null,
                'active' => 1,
                'created_by' => auth()->user()->id,
            ]);
        endif;

        return response()->json(['msg' => 'CSV transaction successfully inserted to transaction.', 'red' => $redirect], 200);
    }

    public function csvUpdateBulk(Request $request){
        $updateRowCount = 0;
        $rows = $request->input('rows', []);

        $redirect = 'NONE';
        if(!empty($rows)){
            foreach ($rows as $index => $row) {
                $id = $row['acc_csv_transaction_id'];
                $id = $row['acc_csv_file_id'];

                $fileid = $row['acc_csv_file_id'];;
                $csvFile = AccCsvFile::find($fileid);
                $csvFileStorage = $csvFile->acc_bank_id;

                $transid = $row['acc_csv_transaction_id'];
                $csvTrans = AccCsvTransaction::find($transid);
                $has_receipts = (isset($csvTrans->has_receipts) && $csvTrans->has_receipts == 1 ? true : false);
                $cto_receipt_name = (isset($csvTrans->cto_receipt_name) && !empty($csvTrans->cto_receipt_name) ? $csvTrans->cto_receipt_name : false);

                $expense = (isset($row['expense']) && $row['expense'] > 0 ? $row['expense'] : 0);
                $income = (isset($row['income']) && $row['income'] > 0 ? $row['income'] : 0);

                $flow = (!empty($expense) && $expense > 0 ? 1 : 0);
                $transaction_amount = ($flow == 1 ? $expense : $income);

                $transaction_date = (isset($row['transdate']) && !empty($row['transdate']) ? date('Y-m-d', strtotime($row['transdate'])) : date('Y-m-d'));
                $invoice_no = (isset($row['invoiceno']) && !empty($row['invoiceno']) ? $row['invoiceno'] : null);
                $invoice_date = (isset($row['invoicedate']) && !empty($row['invoicedate']) ? date('Y-m-d', strtotime($row['invoicedate'])) : null);
                $detail = (isset($row['detail']) && !empty($row['detail']) ? $row['detail'] : null);
                $description = (isset($row['description']) && !empty($row['description']) ? $row['description'] : null);
                $acc_category_id_in = (isset($row['inccategory']) && $row['inccategory'] > 0 ? $row['inccategory'] : null);
                $acc_category_id_out = (isset($row['expcategory']) && $row['expcategory'] > 0 ? $row['expcategory'] : null);
                $transfer_bank_id = (isset($row['transstorage']) && $row['transstorage'] > 0 ? $row['transstorage'] : null);
                $audit_status = (isset($row['auditstatus']) && $row['auditstatus'] > 0 ? $row['auditstatus'] : 0);
                $trans_type = (isset($row['transactiontype']) && $row['transactiontype'] > 0 ? $row['transactiontype'] : 0);

                $lastRow = AccTransaction::orderBy('id', 'DESC')->get()->first();
                $transaction_code = (isset($lastRow->transaction_code)) ? str_replace('TC', '', $lastRow->transaction_code) : '00000';
                $transaction_code = 'TC'.($transaction_code + 1);

                $transfer_type = ($csvTrans->transactiontype > 0 ? 1 : 0);

                $data = [];
                $data['transaction_code'] = $transaction_code;
                $data['transaction_date'] = strtotime($transaction_date);
                $data['transaction_date_2'] = $transaction_date;
                $data['invoice_no'] = $invoice_no;
                $data['invoice_date'] = $invoice_date;
                $data['acc_category_id'] = ($trans_type == 1 ? $acc_category_id_out : ($trans_type == 0 ? $acc_category_id_in : null));
                $data['acc_bank_id'] = $csvFile->acc_bank_id;
                $data['transaction_type'] = $trans_type;
                $data['flow'] = $flow;
                $data['detail'] = $detail;
                $data['description'] = $description;
                $data['transaction_amount'] = $transaction_amount;
                $data['audit_status'] = $audit_status;
                if($trans_type == 2):
                    $data['transfer_bank_id'] = $transfer_bank_id;
                endif;
                $data['created_by'] = auth()->user()->id;

                $transaction = AccTransaction::create($data);
                $docURL = null;
                $documentName = null;
                if($request->hasFile("rows.$index.document")):
                    $document = $request->file("rows.$index.document");
                    $documentName = $transaction_code.'.'.$document->getClientOriginalExtension();
                    $path = $document->storeAs('public/transactions', $documentName, 's3');

                    $userUpdate = AccTransaction::where('id', $transaction->id)->update([
                        'transaction_doc_name' => $documentName,
                    ]);
                    // The uploaded document takes the matched receipt's place.
                    if($path && $cto_receipt_name):
                        CotReceipts::forget($cto_receipt_name);
                    endif;
                elseif(isset($csvFile->has_cto_receipts) && $csvFile->has_cto_receipts == 1 && $has_receipts && !empty($cto_receipt_name)):
                    $this->attachCotReceipt($transaction, $transaction_code, $cto_receipt_name);
                endif;

                if($transaction->id):
                    $updateRowCount += 1;

                    if($trans_type == 2):
                        $lastRow = AccTransaction::orderBy('id', 'DESC')->get()->first();
                        $transaction_code = (isset($lastRow->transaction_code)) ? str_replace('TC', '', $lastRow->transaction_code) : '00000';
                        $transaction_code = 'TC'.($transaction_code + 1);

                        unset($data['transaction_code']);
                        $data['transaction_code'] = $transaction_code;
                        unset($data['acc_bank_id']);
                        $data['acc_bank_id'] = $transfer_bank_id;
                        $data['transfer_id'] = $transaction->id;
                        unset($data['flow']);
                        $data['flow'] = ($flow == 1 ? 0 : 1);
                        unset($data['transfer_bank_id']);
                        $data['transfer_bank_id'] = $csvFile->acc_bank_id;
                        unset($data['transaction_amount']);
                        $data['transaction_amount'] = $transaction_amount;
                        $data['transaction_doc_name'] = $documentName;
                        //$data['transaction_doc_url'] = $docURL;

                        $trnfTrans = AccTransaction::create($data);
                    endif;

                    AccCsvTransaction::where('id', $transid)->forceDelete();
                    $transactionCount = AccCsvTransaction::where('acc_csv_file_id', $fileid)->get()->count();
                    if($transactionCount == 0):
                        AccCsvFile::where('id', $fileid)->forceDelete();
                        $redirect = route('accounts.storage', $csvFileStorage);
                    endif;
                endif;

                if($transaction->id && isset($row['isassets']) && $row['isassets'] == 1):
                    AccAssetRegister::create([
                        'acc_transaction_id' => $transaction->id,
                        'description' => null,
                        'active' => 1,
                        'created_by' => auth()->user()->id,
                    ]);
                endif;
            }
        }

        return response()->json([
            'success' => true,
            'message' => $updateRowCount.' Out of '. count($rows).' rows are inserted',
            'redirect' => $redirect
        ]);
    }

}
