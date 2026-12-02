<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Remove DOMPDF font registry entries whose font files are not on this machine.
 *
 * storage/fonts/installed-fonts.json tells DOMPDF "family X lives in file Y".
 * DOMPDF trusts it completely: once a family is listed it never re-downloads or
 * falls back, it just tries to open file Y. If Y is missing (the registry was
 * written on a developer's machine and committed without the font files, or it
 * holds an absolute path from another computer), every PDF using that family
 * crashes with `Undefined array key ".../storage/fonts/<font>"`.
 *
 * Dropping the dead entry makes DOMPDF use the next font in the CSS stack (or
 * register the font again from an @font-face rule), so the PDF renders.
 *
 * Run by the deploy after `git pull`. Safe to run at any time.
 */
class PruneDompdfFontRegistry extends Command
{
    protected $signature = 'dompdf:prune-fonts {--dry-run : List what would be removed without changing the file}';

    protected $description = 'Remove DOMPDF font registry entries that point at missing font files';

    public function handle(): int
    {
        $fontDir = rtrim(app('dompdf')->getOptions()->getFontDir(), '/\\');
        $registryPath = $fontDir.'/installed-fonts.json';

        if (! is_readable($registryPath)) {
            $this->info('No font registry at '.$registryPath.'; nothing to prune.');

            return self::SUCCESS;
        }

        $registry = json_decode((string) file_get_contents($registryPath), true);
        if (! is_array($registry)) {
            $this->error('Font registry is not valid JSON: '.$registryPath);

            return self::FAILURE;
        }

        $kept = [];
        $removed = [];
        foreach ($registry as $family => $variants) {
            foreach ((array) $variants as $variant => $file) {
                // DOMPDF resolves bare names against the font dir; absolute paths are used as-is.
                $path = $this->isAbsolute($file) ? $file : $fontDir.'/'.$file;

                if ($this->hasMetrics($path)) {
                    $kept[$family][$variant] = $file;
                } else {
                    $removed[] = $family.' / '.$variant.' -> '.$file;
                }
            }
        }

        if (empty($removed)) {
            $this->info('Font registry is clean ('.count($kept).' families).');

            return self::SUCCESS;
        }

        foreach ($removed as $line) {
            $this->line('  missing: '.$line);
        }

        if ($this->option('dry-run')) {
            $this->warn(count($removed).' entr'.(count($removed) === 1 ? 'y' : 'ies').' would be removed (dry run).');

            return self::SUCCESS;
        }

        // Same encoding DOMPDF writes, so later DOMPDF writes produce a small diff.
        file_put_contents($registryPath, json_encode((object) $kept, JSON_PRETTY_PRINT));
        $this->info('Removed '.count($removed).' entr'.(count($removed) === 1 ? 'y' : 'ies').' with missing font files.');

        return self::SUCCESS;
    }

    /** DOMPDF's PDF backend needs the metrics file (or its JSON cache) to open a font. */
    private function hasMetrics(string $path): bool
    {
        foreach (['.ufm', '.ufm.json', '.afm', '.afm.json'] as $ext) {
            if (is_file($path.$ext)) {
                return true;
            }
        }

        return false;
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
