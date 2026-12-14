<?php

namespace App\Services\Accounts;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Capital On Tap receipts: read from the export's ZIP (or from loose files), matched to the CSV's rows and stored
 * for the review page.
 *
 * Capital On Tap names every receipt after its transaction:
 *   13-08-2026T071909 - MIPERMIT NEWHAM - £330.00 - Card 4815.pdf
 *   09-10-2026T073556 - CAKE BOX - £29.99 - Card 1437 - 1 of 2.jpg
 * The date is the CSV's Clearance Date. Date, amount and card must all agree; the merchant only settles a tie.
 * Nothing is guessed: a row with no certain receipt is left for a person (it used to be scored, which put a £41.47
 * Amazon receipt on a £4.95 Lidl row).
 */
class CotReceipts
{
    private const NAME = '/^(\d{2}-\d{2}-\d{4})T(\d{6}) - (.*) - [^\d]{0,6}([\d,]+\.\d{2}) - Card (\d{4})(?: - (\d+) of (\d+))?\.(\w+)$/u';
    private const MAX_FILE = 50 * 1024 * 1024;
    private const MAX_ENTRIES = 20000;

    /** @var array<string, array> receipts by date|time|merchant|amount|card, each with its parts */
    private array $receipts = [];

    /** @var ZipArchive[] */
    private array $zips = [];

    /** Files that are no receipt by their type or their name. @var string[] */
    public array $ignored = [];

    public function __construct(private string $workDir)
    {
    }

    /** Add a chosen file: a ZIP is opened, anything else is a receipt itself. */
    public function add(string $name, string $path): void
    {
        if ($this->extension($name) === 'zip') {
            $this->addZip($name, $path);
        } else {
            $this->addReceipt($name, ['path' => $path]);
        }
    }

    public function count(): int
    {
        return count($this->receipts);
    }

    /**
     * @param array<int, array{date: ?string, amount: float, card: string, merchant: string}> $rows
     * @return array{matched: array<int, string>, shared: int[], unused: string[]} matched: row index => receipt key
     */
    public function match(array $rows): array
    {
        $rowSets = $receiptSets = $matched = $shared = [];
        foreach ($rows as $i => $row) {
            $rowSets[$this->key($row)][$i] = $this->plain($row['merchant']);
        }
        foreach ($this->receipts as $key => $receipt) {
            $receiptSets[$this->key($receipt)][$key] = $this->plain($receipt['merchant']);
        }

        foreach ($rowSets as $set => $rowNames) {
            $left = $receiptSets[$set] ?? [];
            if (!$left) {
                continue;
            }
            foreach (array_unique($rowNames) as $merchant) {
                $sameRows = array_keys($rowNames, $merchant, true);
                $sameReceipts = array_keys($left, $merchant, true);
                // More receipts than rows: no telling which is whose, so a person decides.
                if (!$sameReceipts || count($sameReceipts) > count($sameRows)) {
                    continue;
                }
                sort($sameReceipts); // by time of day
                foreach ($sameRows as $n => $i) {
                    // Identical purchases come out of the export under one file name, so one file: both rows get it.
                    $receipt = $sameReceipts[$n] ?? end($sameReceipts);
                    $matched[$i] = $receipt;
                    if (!isset($sameReceipts[$n])) {
                        $shared[] = $i;
                    }
                }
                $left = array_diff_key($left, array_flip($sameReceipts));
                $rowNames = array_diff_key($rowNames, array_flip($sameRows));
            }
            // One row and one receipt left with the same date, amount and card: the merchant is only spelt differently.
            if (count($rowNames) === 1 && count($left) === 1) {
                $matched[array_key_first($rowNames)] = array_key_first($left);
            }
        }

        $unused = array_diff(array_keys($this->receipts), $matched);

        return [
            'matched' => $matched,
            'shared' => $shared,
            'unused' => array_values(array_map(fn ($key) => $this->receipts[$key]['parts'][0]['name'], $unused)),
        ];
    }

    /**
     * Put a receipt in the upload's folder and return its name there ("87-x7Kd…/13-08-2026T… .pdf", as kept in
     * cto_receipt_name), or null when the file is not what its name says. Several parts become one document.
     */
    public function store(string $key, string $folder, string $suffix = ''): ?string
    {
        $receipt = $this->receipts[$key];
        ksort($receipt['parts']);
        $parts = [];
        foreach ($receipt['parts'] as $part) {
            $path = $this->extract($part);
            $type = $path ? $this->type($path, $this->extension($part['name'])) : null;
            if (!$type) {
                return null;
            }
            $parts[] = ['path' => $path, 'type' => $type, 'name' => $part['name']];
        }

        $base = preg_replace('/(?: - \d+ of \d+)?\.\w+$/u', '', $receipt['parts'][array_key_first($receipt['parts'])]['name']);
        // The name becomes part of a link, where # % and ? would cut it short ("Costco Wholesale #113").
        $base = trim(Str::limit(preg_replace('/[^\p{L}\p{N} £.,&()_-]+/u', '', $base), 140, '')).$suffix;

        if (count($parts) === 1) {
            [$source, $type] = [$parts[0]['path'], $parts[0]['type']];
        } else {
            [$source, $type] = $this->join($parts);
        }

        $name = $folder.'/'.$base.'.'.$type;
        $stream = fopen($source, 'rb');
        $stored = Storage::disk('local')->put('public/receipts/'.$name, $stream);
        is_resource($stream) && fclose($stream);

        return $stored ? $name : null;
    }

    /** A folder of the upload's own: the same file name in another upload must not replace this one's. */
    public static function folder(int $csvFileId): string
    {
        return $csvFileId.'-'.Str::random(20);
    }

    /** Delete a stored receipt, and its upload's folder with the last one. */
    public static function forget(string $name): void
    {
        $disk = Storage::disk('local');
        $disk->delete('public/receipts/'.$name);
        $folder = dirname($name);
        if ($folder !== '.' && !$disk->files('public/receipts/'.$folder)) {
            $disk->deleteDirectory('public/receipts/'.$folder);
        }
    }

    public function close(): void
    {
        array_map(fn (ZipArchive $zip) => $zip->close(), $this->zips);
        $this->zips = [];
        File::deleteDirectory($this->workDir);
    }

    private function addZip(string $name, string $path, bool $nested = false): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new CotReceiptException($name.' could not be opened. Check that it is a complete .zip file and upload it again.');
        }
        $this->zips[] = $zip;
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new CotReceiptException($name.' holds too many files to be a receipts export.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $entry = basename(str_replace('\\', '/', $stat['name']));
            // Folders, and the copies and settings a Mac adds to every ZIP it makes.
            if (str_ends_with($stat['name'], '/') || str_contains($stat['name'], '__MACOSX/') || str_starts_with($entry, '.')) {
                continue;
            }
            if (($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE) {
                throw new CotReceiptException($name.' is password protected. Upload it without a password.');
            }

            $extension = $this->extension($entry);
            if ($extension === 'zip' && !$nested) {
                // The whole "Transactions export" folder zipped again: the receipts ZIP is inside it.
                $inner = $this->extract(['zip' => $zip, 'index' => $i, 'name' => $entry], CotReceiptUpload::MAX_TOTAL);
                $inner && $this->addZip($entry, $inner, true);
            } elseif ($extension !== 'csv') {
                $this->addReceipt($entry, ['zip' => $zip, 'index' => $i]);
            }
        }
    }

    private function addReceipt(string $name, array $source): void
    {
        if (!in_array($this->extension($name), CotReceiptUpload::EXTENSIONS, true) || !preg_match(self::NAME, $name, $m)) {
            $this->ignored[] = $name;

            return;
        }
        [, $date, $time, $merchant, $amount, $card, $part] = $m;
        $key = implode('|', [$date, $time, $merchant, $amount, $card]);
        $this->receipts[$key] ??= [
            'date' => substr($date, 6).'-'.substr($date, 3, 2).'-'.substr($date, 0, 2),
            'amount' => (float) str_replace(',', '', $amount),
            'card' => $card,
            'merchant' => $merchant,
            'parts' => [],
        ];
        $this->receipts[$key]['parts'][max(0, (int) $part - 1)] = $source + ['name' => $name];
    }

    /** One ZIP entry written to the work folder under a name of ours, so a path inside the ZIP cannot lead elsewhere. */
    private function extract(array $part, int $limit = self::MAX_FILE): ?string
    {
        if (isset($part['path'])) {
            return $part['path'];
        }
        File::ensureDirectoryExists($this->workDir);
        $path = $this->workDir.'/'.Str::random(16);
        $in = $part['zip']->getStreamIndex($part['index']);
        $out = fopen($path, 'wb');
        $bytes = $in ? stream_copy_to_stream($in, $out, $limit + 1) : 0;
        $in && fclose($in);
        fclose($out);

        return $bytes > 0 && $bytes <= $limit && $bytes === $part['zip']->statIndex($part['index'])['size'] ? $path : null;
    }

    /** The extension the content deserves: it is served from the site, so a page named .jpg must not get through. */
    private function type(string $path, string $extension): ?string
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return match (true) {
            $mime === 'application/pdf' => 'pdf',
            $mime === 'image/jpeg' => 'jpg',
            $mime === 'image/png' => 'png',
            $extension === 'txt' && str_starts_with($mime, 'text/') => 'txt',
            default => null,
        };
    }

    /** Photos of one receipt ("1 of 2", "2 of 2") as one PDF; parts that are no photo go together in a ZIP. */
    private function join(array $parts): array
    {
        File::ensureDirectoryExists($this->workDir);
        $path = $this->workDir.'/'.Str::random(16);

        if (array_diff(array_column($parts, 'type'), ['jpg', 'png'])) {
            $zip = new ZipArchive();
            $zip->open($path, ZipArchive::CREATE);
            foreach ($parts as $part) {
                $zip->addFile($part['path'], $part['name']);
            }
            $zip->close();

            return [$path, 'zip'];
        }

        $pages = '';
        foreach ($parts as $n => $part) {
            [$width, $height] = getimagesize($part['path']);
            // A4 less its margins, in points
            $scale = min(555 / $width, 800 / $height);
            $pages .= '<div style="text-align:center;'.($n ? 'page-break-before:always;' : '').'"><img style="width:'.round($width * $scale).'pt;height:'.round($height * $scale).'pt" src="data:image/'.($part['type'] === 'jpg' ? 'jpeg' : 'png').';base64,'.base64_encode(File::get($part['path'])).'"></div>';
        }
        File::put($path, Pdf::loadHTML('<style>@page{margin:20pt}body{margin:0}</style>'.$pages)->setPaper('a4')->output());

        return [$path, 'pdf'];
    }

    private function key(array $item): string
    {
        return $item['date'].'|'.number_format($item['amount'], 2, '.', '').'|'.$item['card'];
    }

    private function plain(string $merchant): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($merchant));
    }

    private function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }
}
