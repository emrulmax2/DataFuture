<?php

namespace App\Services\Accounts;

use App\Models\AccTransaction;

/**
 * A Capital On Tap "Transactions" CSV, read into rows for the review page.
 *
 * Its signs are the other way round from a bank's statement: a purchase is positive, money coming back is negative.
 * Money in follows how these have always been entered by hand on the Capital On Tap storage:
 *   a refund                       an Expense with its amount under Deposit, so it comes off the category it was spent in;
 *   "Payment made (Direct Debit)"  a Transfer in from the bank that paid it. Uploading that bank's own statement
 *                                  already records it, so one that is in the accounts is left out, not doubled.
 */
class CotStatement
{
    private const HEADER = [0 => 'Clearance Date', 3 => 'Amount', 6 => 'Merchant Name', 7 => 'Card Ending', 12 => 'Has Receipts'];

    private const EXPENSE = 1;
    private const TRANSFER = 2;

    /** @return array<int, array{date: ?string, merchant: string, amount: float, card: string, type: int, flow: int, has_receipt: bool}> */
    public static function rows(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle) ?: [];
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? ''));
        foreach (self::HEADER as $column => $title) {
            if (strcasecmp(trim((string) ($header[$column] ?? '')), $title) !== 0) {
                fclose($handle);
                throw new CotReceiptException('That is not a Capital On Tap transactions CSV ("'.$title.'" is missing). Export it again, or turn COT Receipts Upload off for a bank statement.');
            }
        }

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if (trim(implode('', $line)) === '') {
                continue;
            }
            $amount = (float) str_replace([',', '£', ' '], '', (string) ($line[3] ?? ''));
            $description = self::clean($line[2] ?? '');
            $in = $amount < 0;
            $rows[] = [
                'date' => self::date((string) ($line[0] ?? '')),
                'merchant' => self::clean($line[6] ?? '') ?: $description,
                'amount' => abs($amount),
                'card' => substr(trim((string) ($line[7] ?? '')), -4),
                'type' => $in && str_starts_with(strtolower($description), 'payment made') ? self::TRANSFER : self::EXPENSE,
                'flow' => $in ? 0 : 1,
                'has_receipt' => strcasecmp(trim((string) ($line[12] ?? '')), 'Yes') === 0,
            ];
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Payments to the card that are in the accounts already, as transfers on the same day for the same amount.
     *
     * @return array<int, string> row index => transaction code
     */
    public static function recorded(array $rows, int $bankId): array
    {
        $codes = [];
        foreach ($rows as $i => $row) {
            if ($row['type'] !== self::TRANSFER || !$row['date']) {
                continue;
            }
            $code = AccTransaction::where('acc_bank_id', $bankId)
                ->where('transaction_type', self::TRANSFER)->where('flow', $row['flow'])
                ->whereDate('transaction_date_2', $row['date'])
                ->whereRaw('ROUND(transaction_amount, 2) = ?', [number_format($row['amount'], 2, '.', '')])
                ->whereNotIn('transaction_code', $codes)
                ->orderBy('id')->value('transaction_code');
            if ($code) {
                $codes[$i] = $code;
            }
        }

        return $codes;
    }

    /** dd/mm/yyyy, or d/m/yy once Excel has saved the file. */
    private static function date(string $value): ?string
    {
        if (!preg_match('#^\s*(\d{1,2})/(\d{1,2})/(\d{4}|\d{2})\b#', $value, $m) || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', strlen($m[3]) === 2 ? 2000 + (int) $m[3] : $m[3], $m[2], $m[1]);
    }

    private static function clean(?string $text): string
    {
        $text = (string) $text;
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');

        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
