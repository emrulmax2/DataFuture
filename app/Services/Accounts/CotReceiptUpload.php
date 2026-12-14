<?php

namespace App\Services\Accounts;

use Illuminate\Support\Facades\File;

/**
 * The receipts of an Upload CSV, sent in pieces before the form itself is posted.
 *
 * A Capital On Tap export is one ZIP of several hundred MB, and PHP takes only `max_file_uploads` (20) files
 * a request and drops the rest without a word. So the browser sends every chosen file here in small pieces,
 * which are put back together in a folder of the uploader's own; csvStore reads that folder and deletes it.
 */
class CotReceiptUpload
{
    public const EXTENSIONS = ['zip', 'pdf', 'jpg', 'jpeg', 'png', 'txt'];
    public const MAX_TOTAL = 3 * 1024 * 1024 * 1024;
    public const MAX_FILES = 2000;

    private const KEEP_HOURS = 24;

    public function __construct(private int $userId)
    {
    }

    /**
     * Add one piece. Returns how many bytes of the file are here now: when that is not where the browser thought
     * it was (a piece whose answer got lost), it carries on from this number instead of starting again.
     */
    public function append(string $token, int $index, string $name, int $offset, string $piecePath): int
    {
        $this->prune();
        $dir = $this->dir($token);
        File::ensureDirectoryExists($dir);

        $path = $dir.'/'.$index.'.part';
        clearstatcache(true, $path);
        $have = is_file($path) ? filesize($path) : 0;
        if ($offset !== $have) {
            return $have;
        }
        if ($this->size($dir) + filesize($piecePath) > self::MAX_TOTAL) {
            throw new CotReceiptException('The receipts are larger than 3 GB. Upload them in smaller parts.');
        }

        $in = fopen($piecePath, 'rb');
        $out = fopen($path, 'ab');
        $copied = $in && $out ? stream_copy_to_stream($in, $out) : false;
        $in && fclose($in);
        $out && fclose($out);
        if ($copied !== filesize($piecePath)) {
            throw new CotReceiptException('The server could not save the receipts. Please try again.');
        }
        if ($offset === 0) {
            File::put($dir.'/'.$index.'.name', $name);
        }

        return $have + $copied;
    }

    /** @return array<int, array{name: string, path: string}> the files as they were chosen */
    public function files(string $token): array
    {
        $files = [];
        foreach (glob($this->dir($token).'/*.part') ?: [] as $path) {
            $name = preg_replace('/\.part$/', '.name', $path);
            $files[(int) basename($path)] = ['name' => is_file($name) ? File::get($name) : basename($path), 'path' => $path];
        }
        ksort($files);

        return array_values($files);
    }

    public function workDir(string $token): string
    {
        $dir = $this->dir($token).'/work';
        File::ensureDirectoryExists($dir);

        return $dir;
    }

    public function delete(string $token): void
    {
        File::deleteDirectory($this->dir($token));
    }

    /** The token comes from the browser, so it must be a plain UUID, and the folder is the signed-in user's. */
    private function dir(string $token): string
    {
        if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $token)) {
            throw new CotReceiptException('The receipts upload was not recognised. Please choose the files again.');
        }

        return $this->root().'/'.$this->userId.'-'.$token;
    }

    private function root(): string
    {
        return storage_path('app/cot-receipt-uploads');
    }

    private function size(string $dir): int
    {
        return array_sum(array_map('filesize', glob($dir.'/*.part') ?: []));
    }

    /** Uploads that were started and never finished (a closed tab). */
    private function prune(): void
    {
        foreach (glob($this->root().'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - self::KEEP_HOURS * 3600) {
                File::deleteDirectory($dir);
            }
        }
    }
}
