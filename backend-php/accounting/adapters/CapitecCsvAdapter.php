<?php
// Parses a Capitec "Transaction History" CSV export into the normalized transaction
// shape used by accounting_transactions. Format, verified against real exports for
// 3 different accounts (2026-08-08):
//
//   Nr,Account,Posting Date,Transaction Date,Description,Original Description,
//   Parent Category,Category,Money In,Money Out,Fee,Balance
//
// - One account number per file (Account column is constant throughout).
// - Rows are ordered oldest-first (Nr ascending).
// - Money In / Money Out are mutually exclusive per row; Fee is a separate signed
//   column (negative) and can appear on its own row (e.g. "Capitec Pay Fee").
// - Money Out and Fee are already negative in the source; Money In is positive.
// - Balance is BLANK (not zero) on pure notification rows with no actual money
//   movement -- e.g. "Eft Debit Order Insufficient Funds" bounce notices. Must be
//   treated as unknown/null, not coerced to 0, or a running-balance reconstruction
//   silently corrupts. Confirmed real example, same file, two consecutive rows:
//     115,...,Debit Order Fee,...,,,-3.00,4166.99
//     116,...,Eft Debit Order Insufficient Funds (R5 659.00)...,,,,,,      <- blank Balance
//     117,...,Eft Debit Order Insufficient Funds Fee,...,,,-6.00,4160.99
//
// This class is a pure parser: no DB access, no side effects. Returns an array of
// associative arrays matching accounting_transactions columns (minus id/import_id,
// which the importer that calls this fills in).

class CapitecCsvAdapter {

    const EXPECTED_HEADER = ['Nr','Account','Posting Date','Transaction Date','Description',
        'Original Description','Parent Category','Category','Money In','Money Out','Fee','Balance'];

    // Cheap sniff used by the bank-detection step before committing to this adapter.
    public static function detect($filePath) {
        $handle = fopen($filePath, 'r');
        if (!$handle) return false;
        $header = fgetcsv($handle);
        fclose($handle);
        return $header === self::EXPECTED_HEADER;
    }

    // Returns ['account_number' => string, 'transactions' => array[]]
    public static function parse($filePath) {
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            throw new Exception("Could not open file: $filePath");
        }

        $header = fgetcsv($handle);
        if ($header !== self::EXPECTED_HEADER) {
            fclose($handle);
            throw new Exception('Unexpected Capitec CSV header — file format may have changed');
        }

        $transactions = [];
        $accountNumber = null;
        $rowNum = 1;

        while (($row = fgetcsv($handle)) !== false) {
            $rowNum++;
            if (count($row) !== 12) {
                // Malformed row (wrong column count) -- surface it rather than silently
                // dropping or misaligning fields.
                throw new Exception("Row $rowNum has " . count($row) . " columns, expected 12: " . implode(',', $row));
            }

            [$nr, $account, $postingDate, $transactionDate, $description, $originalDescription,
             $parentCategory, $category, $moneyInRaw, $moneyOutRaw, $feeRaw, $balanceRaw] = $row;

            if ($accountNumber === null) {
                $accountNumber = $account;
            }

            $moneyIn  = self::toFloatOrZero($moneyInRaw);
            $moneyOut = self::toFloatOrZero($moneyOutRaw);
            $fee      = self::toFloatOrZero($feeRaw);
            $amount   = round($moneyIn + $moneyOut + $fee, 2);

            // Balance: NULL (not 0) when the source left it blank.
            $balanceAfter = ($balanceRaw === '' || $balanceRaw === null) ? null : (float)$balanceRaw;

            // Defensive whitespace normalization -- same fix as FnbCsvAdapter (2026-08-14):
            // an inconsistent-whitespace description changes the import fingerprint and lets
            // a re-export of the same statement re-insert already-imported rows as "new".
            // Capitec's CSV columns are clean-delimited so this hasn't been observed here,
            // but it's cheap insurance against the same class of bug.
            $description = preg_replace('/\s+/', ' ', trim($description));

            $transactions[] = [
                'posting_date'          => $postingDate,
                'transaction_date'      => $transactionDate !== '' ? $transactionDate : null,
                'description'           => $description,
                'original_description'  => $originalDescription !== '' ? $originalDescription : null,
                'bank_parent_category'  => $parentCategory !== '' ? $parentCategory : null,
                'bank_category'         => $category !== '' ? $category : null,
                'money_in'              => $moneyIn,
                'money_out'             => $moneyOut,
                'fee'                   => $fee,
                'amount'                => $amount,
                'balance_after'         => $balanceAfter,
            ];
        }

        fclose($handle);

        return [
            'bank' => 'capitec',
            'account_number' => $accountNumber,
            'transactions' => $transactions,
        ];
    }

    private static function toFloatOrZero($raw) {
        $raw = trim($raw);
        return $raw === '' ? 0.0 : (float)$raw;
    }
}
