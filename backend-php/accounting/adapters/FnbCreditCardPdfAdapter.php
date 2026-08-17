<?php
// Parses FNB credit card statement text -- NOT a raw PDF. This server has no
// pdftotext/poppler-utils installed (confirmed 2026-08-09, shared hosting, shell_exec
// works but the binary itself isn't present), so PDF text extraction can't happen
// server-side. The workflow is: extract text from the PDF elsewhere (`pdftotext -table
// statement.pdf output.txt`) and upload the resulting .txt file through this same import
// endpoint -- this adapter detects and parses that extracted-text format specifically.
//
// Why `-table` mode specifically: FNB's default `-layout` extraction scrambles credit
// card statements badly (date/description/amount split across misaligned lines, unlike
// the debit account PDF which is merely unreliable -- this one is worse). `-table` mode
// keeps each transaction as one line: "DD Mon YYYY  Description  Fee  Amount CR|DR
// Balance CR|DR", validated against a real statement (150/150 lines parsed correctly, 0
// sign mismatches, 0 date+amount+description collisions). One structural gotcha found
// and handled: a form-feed character (\x0c, standard PDF page-break marker) prefixes the
// first line of each new page and must be stripped, or the header-repeat line on that
// page silently fails to match the skip patterns and gets swallowed into the previous
// transaction's description instead.
//
// balance_after is intentionally always NULL for this adapter: the extracted "Balance"
// column reads "0.00 CR" for every single row in the real statement (not a genuine
// per-transaction running balance, some quirk of how FNB renders credit card statements)
// -- storing it as real data would be actively misleading, and cross-file/cross-row
// dedup already works fine without it (confirmed: 0 collisions on date+amount+description
// alone across the real 150-transaction statement).

class FnbCreditCardPdfAdapter {

    const SKIP_PATTERNS = [
        '/^\s*$/', '/^\.$/', '/^Transaction History/', '/^Nickname:/', '/^Selected Account:/',
        '/^Date:/', '/^Current Balance:/', '/^Date\s+Description/', '/^Printed \d{4}/',
        '/^info@fnb/i', '/^Address:/', '/^Tel:/',
    ];

    const TXN_PATTERN = '/^(\d{1,2}\s+\w+\s+\d{4})\s+(.*?)\s+(-?[\d,]+\.\d{2})\s+(-?[\d,]+\.\d{2})\s+(CR|DR)\s+(-?[\d,]+\.\d{2})\s+(CR|DR)\s*$/';

    public static function detect($filePath) {
        $head = file_get_contents($filePath, false, null, 0, 4000);
        if ($head === false) return false;
        return strpos($head, 'Transaction History') !== false
            && preg_match('/Selected Account:\s*(\d{4,}\*{4,}\d{3,})/', $head)
            && strpos($head, 'Credit Card') !== false;
    }

    // Returns ['account_number' => string, 'nickname' => string|null, 'transactions' => array[]]
    public static function parse($filePath) {
        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new Exception("Could not open file: $filePath");
        }
        $content = str_replace("\x0c", '', $content); // strip page-break form-feed markers

        if (!preg_match('/Nickname:\s*(.+)/', $content, $m)) {
            throw new Exception('Could not find Nickname line -- unexpected file format');
        }
        $nickname = trim($m[1]);

        if (!preg_match('/Selected Account:\s*(\d{4,}\*{4,}\d{3,})/', $content, $m)) {
            throw new Exception('Could not find Selected Account line -- unexpected file format');
        }
        $accountNumber = trim($m[1]);

        $lines = explode("\n", $content);

        $transactions = [];
        foreach ($lines as $line) {
            $line = rtrim($line, "\r\n");
            // Checked one pattern at a time rather than joined into one alternation --
            // an earlier version built a single regex by stripping '/' delimiters off each
            // pattern and rejoining them, which silently mangled the one pattern with an
            // '/i' modifier (the trailing '/i' became literal pattern text, not a flag,
            // corrupting the whole combined regex enough that some but not all footer/
            // header lines stopped matching). Confirmed via real imported data: page-break
            // footer text ("Printed 2026-08-09... Tel: 0860 11 22 44") leaked into a
            // handful of transaction descriptions. This per-pattern loop has no such
            // failure mode.
            $isSkipLine = false;
            foreach (self::SKIP_PATTERNS as $pattern) {
                if (preg_match($pattern, $line)) { $isSkipLine = true; break; }
            }
            if ($isSkipLine) continue;

            if (preg_match(self::TXN_PATTERN, $line, $m)) {
                [, $dateRaw, $desc, , $amountRaw, $sign] = $m;
                $amount = (float)str_replace(',', '', $amountRaw);
                // Sign is already reflected in $amountRaw's own minus (validated: 0
                // mismatches against the DR/CR marker across a real statement), but
                // enforce it defensively rather than trust the source blindly.
                if ($sign === 'DR' && $amount > 0) $amount = -$amount;
                if ($sign === 'CR' && $amount < 0) $amount = -$amount;

                $postingDate = self::parseDate(trim($dateRaw));
                $transactions[] = [
                    'posting_date'          => $postingDate,
                    'transaction_date'      => null,
                    'description'           => trim(preg_replace('/\s+/', ' ', $desc)),
                    'original_description'  => null,
                    'bank_parent_category'  => null,
                    'bank_category'         => null,
                    'money_in'              => $amount > 0 ? $amount : 0.0,
                    'money_out'             => $amount < 0 ? $amount : 0.0,
                    'fee'                   => 0.0,
                    'amount'                => $amount,
                    'balance_after'         => null, // see class comment -- source data is unreliable, always 0.00
                ];
            } else {
                // Continuation line (merchant city, extra reference) -- attach to the
                // previous transaction's description rather than drop it.
                $stripped = trim($line);
                if ($stripped !== '' && count($transactions) > 0) {
                    $last = count($transactions) - 1;
                    $transactions[$last]['description'] = trim($transactions[$last]['description'] . ' ' . $stripped);
                }
            }
        }

        return [
            'bank' => 'fnb',
            'account_number' => $accountNumber,
            'nickname' => $nickname,
            'transactions' => $transactions,
        ];
    }

    // "25 May 2026" -> "2026-05-25"
    private static function parseDate($raw) {
        $raw = preg_replace('/\s+/', ' ', $raw);
        $dt = DateTime::createFromFormat('d M Y', $raw);
        if (!$dt) {
            throw new Exception("Could not parse date: $raw");
        }
        return $dt->format('Y-m-d');
    }
}
