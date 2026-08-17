<?php
// Parses an FNB "Account Transaction History" CSV export into the normalized
// transaction shape used by accounting_transactions. Format, verified against a
// real export (2026-08-08), is NOT a clean table -- it has a 6-line account-info
// header block before the actual column header:
//
//   ACCOUNT TRANSACTION HISTORY
//   <blank>
//   Name:, Bowayne, Hewetson
//   Account:, 62820863290, [Debit Gold Business]
//   Balance:, 1799.95, 603.62
//   <blank>
//   Date, Amount, Balance, Description
//   2026/08/08, 1000.00, 1799.95, Loan Stac en petrol
//   ...
//
// - Single signed Amount column (positive = money in, negative = money out) --
//   unlike Capitec's split Money In / Money Out / Fee columns.
// - Rows are ordered newest-first (descending date). Confirmed by balance
//   continuity across all 237 consecutive row-pairs in the real export:
//   balance[i] == balance[i+1] + amount[i], with zero mismatches.
// - No embedded commas or quoting in descriptions in the real export, but parsed
//   defensively via explode(...,4) (Date, Amount, Balance, Description) rather than
//   a naive count(explode(',')) === 4 check, in case a future export's description
//   contains a comma.
// - No separate Fee column -- FNB bank fees appear as ordinary negative-amount rows
//   (e.g. "#MONTHLY ACCOUNT FEE", "#SERVICE FEES"); classification happens later in
//   the rules/categorization layer, not in this parser.
//
// This class is a pure parser: no DB access, no side effects. Returns an array of
// associative arrays matching accounting_transactions columns (minus id/import_id,
// which the importer that calls this fills in).

class FnbCsvAdapter {

    const TITLE_LINE = 'ACCOUNT TRANSACTION HISTORY';
    const COLUMN_HEADER = 'Date, Amount, Balance, Description';

    public static function detect($filePath) {
        $handle = fopen($filePath, 'r');
        if (!$handle) return false;
        $firstLine = trim(fgets($handle));
        fclose($handle);
        return $firstLine === self::TITLE_LINE;
    }

    // Returns ['account_number' => string, 'nickname' => string|null, 'transactions' => array[]]
    public static function parse($filePath) {
        $lines = file($filePath, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new Exception("Could not open file: $filePath");
        }
        if (count($lines) < 7 || trim($lines[0]) !== self::TITLE_LINE) {
            throw new Exception('Unexpected FNB CSV header — file format may have changed');
        }

        // Line 3 (0-indexed 3): "Account:, 62820863290, [Debit Gold Business]"
        $accountLine = str_getcsv($lines[3]);
        $accountNumber = trim($accountLine[1] ?? '');
        $nickname = isset($accountLine[2]) ? trim($accountLine[2], " []") : null;

        // Line 6 (0-indexed 6) must be the column header.
        $headerLine = implode(', ', array_map('trim', str_getcsv($lines[6])));
        if ($headerLine !== self::COLUMN_HEADER) {
            throw new Exception('Unexpected FNB CSV column header on line 7 — file format may have changed: ' . $lines[6]);
        }

        $transactions = [];
        for ($i = 7; $i < count($lines); $i++) {
            $line = $lines[$i];
            if (trim($line) === '') continue;

            $parts = explode(',', $line, 4);
            if (count($parts) !== 4) {
                throw new Exception('Row ' . ($i + 1) . " has " . count($parts) . " fields, expected 4: $line");
            }

            [$dateRaw, $amountRaw, $balanceRaw, $description] = $parts;
            $date = trim($dateRaw);       // 'YYYY/MM/DD'
            $amount = (float)trim($amountRaw);
            $balance = trim($balanceRaw) === '' ? null : (float)trim($balanceRaw);
            // FNB pads description to a fixed column width with internal spaces, and that
            // padding is NOT stable between exports of the same account (confirmed 2026-08-14:
            // a re-export of the same statement came back with different internal spacing,
            // which changed the fingerprint hash and let 144 already-imported transactions
            // get inserted a second time). Collapsing to single spaces keeps the fingerprint
            // -- and the on-screen description -- stable across re-exports.
            $description = preg_replace('/\s+/', ' ', trim($description));

            $postingDate = str_replace('/', '-', $date); // -> 'YYYY-MM-DD', matches DATE column format

            $transactions[] = [
                'posting_date'          => $postingDate,
                'transaction_date'      => null, // FNB CSV is date-only, no time component
                'description'           => $description,
                'original_description'  => null, // FNB gives no separate raw/original field
                'bank_parent_category'  => null,  // FNB gives no category at all, unlike Capitec
                'bank_category'         => null,
                // FNB has one signed Amount column; normalize into Capitec's shape so both
                // banks feed the same downstream table without special-casing per bank.
                'money_in'              => $amount > 0 ? $amount : 0.0,
                'money_out'             => $amount < 0 ? $amount : 0.0,
                'fee'                   => 0.0,
                'amount'                => $amount,
                'balance_after'         => $balance,
            ];
        }

        return [
            'bank' => 'fnb',
            'account_number' => $accountNumber,
            'nickname' => $nickname,
            'transactions' => $transactions,
        ];
    }
}
