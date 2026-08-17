<?php
// Bank statement import: accepts a CSV upload, detects Capitec vs FNB format,
// parses it via the matching adapter (backend-php/accounting/adapters/), and stores
// normalized rows in accounting_transactions. Pure data-layer step -- does not
// categorize, match against invoices, or touch payments/invoices in any way.
//
// Dedupe is two-layered:
//   - whole-file: accounting_imports.source_hash (sha256 of the raw upload) rejects
//     re-uploading the exact same export twice.
//   - per-row: accounting_transactions.fingerprint (sha256 of bank_account_id +
//     posting_date + amount + description) lets two exports with an overlapping
//     date range be imported without duplicating the overlapping rows -- expected
//     since a bank export is normally "everything up to today", so consecutive
//     monthly exports overlap by design.

class AccountingImportController {
    private $pdo;
    private $payload;
    private $audit;

    public function __construct($pdo, $payload = null) {
        $this->pdo = $pdo;
        $this->payload = $payload;
        $this->audit = new AuditLogger($pdo, $payload['user_id'] ?? null);
    }

    public function handle($action, $method, $id = null) {
        if ($method === 'POST' && !$id) return $this->import();
        if ($method === 'GET' && !$id) return $this->list();
        if ($method === 'GET' && $id && $action === 'transactions') return $this->transactions($id);
        if ($method === 'GET' && $id) return $this->get($id);

        http_response_code(404);
        echo Response::error('Not found', 404);
    }

    private function import() {
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            echo Response::error('No file uploaded, or upload failed', 400);
            return;
        }

        $tmpPath = $_FILES['file']['tmp_name'];
        $originalName = $_FILES['file']['name'];

        // sourceType feeds the accounting_imports.source_type column and, more importantly,
        // which adapter's parse() gets called below -- FnbCreditCardPdfAdapter reads
        // pdftotext-extracted text (this server has no pdftotext binary to extract PDFs
        // itself, confirmed 2026-08-09), not the two CSV formats.
        if (CapitecCsvAdapter::detect($tmpPath)) {
            $bank = 'capitec'; $adapter = 'CapitecCsvAdapter'; $sourceType = 'csv';
        } elseif (FnbCsvAdapter::detect($tmpPath)) {
            $bank = 'fnb'; $adapter = 'FnbCsvAdapter'; $sourceType = 'csv';
        } elseif (FnbCreditCardPdfAdapter::detect($tmpPath)) {
            $bank = 'fnb'; $adapter = 'FnbCreditCardPdfAdapter'; $sourceType = 'pdf';
        } else {
            echo Response::error('Unrecognized statement format -- expected a Capitec CSV, FNB CSV, or FNB credit card pdftotext-extracted text file', 422);
            return;
        }

        $sourceHash = hash_file('sha256', $tmpPath);

        $dupeStmt = $this->pdo->prepare("SELECT id, filename, imported_at FROM accounting_imports WHERE source_hash = ?");
        $dupeStmt->execute([$sourceHash]);
        $dupe = $dupeStmt->fetch();
        if ($dupe) {
            echo Response::error(
                "This exact file was already imported as \"{$dupe['filename']}\" on {$dupe['imported_at']}",
                409
            );
            return;
        }

        try {
            $parsed = $adapter::parse($tmpPath);
        } catch (Exception $e) {
            echo Response::error('Could not parse statement: ' . $e->getMessage(), 422);
            return;
        }

        $accountNumber = $parsed['account_number'];
        $nickname = $parsed['nickname'] ?? null;

        if (!$accountNumber) {
            echo Response::error('Could not determine the account number from this statement', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $bankAccountId = $this->getOrCreateBankAccount($bank, $accountNumber, $nickname);

            $importStmt = $this->pdo->prepare("
                INSERT INTO accounting_imports (bank_account_id, filename, source_type, source_hash, row_count, imported_by)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $importStmt->execute([
                $bankAccountId, $originalName, $sourceType, $sourceHash,
                count($parsed['transactions']), $this->payload['user_id'] ?? null
            ]);
            $importId = $this->pdo->lastInsertId();

            $insertStmt = $this->pdo->prepare("
                INSERT IGNORE INTO accounting_transactions
                    (import_id, bank_account_id, fingerprint, posting_date, transaction_date,
                     description, original_description, bank_parent_category, bank_category,
                     money_in, money_out, fee, amount, balance_after)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $inserted = 0;
            $skippedDuplicates = 0;
            foreach ($parsed['transactions'] as $t) {
                // balance_after is included deliberately, not just for extra safety: real
                // statements can contain two genuinely distinct same-day transactions with
                // identical description+amount (e.g. two flat -R1.00 "Capitec Pay Fee" rows
                // triggered by two separate payments on the same day) -- date+amount+description
                // alone collides on those and silently drops a real transaction. The running
                // balance almost always differs between them and disambiguates correctly.
                // Confirmed against real data: 53/1025 real transactions were being wrongly
                // treated as duplicates before this field was added; only 1 same-value zero-money
                // decline-notice row still collides (blank balance both times, $0 impact).
                $fingerprint = hash('sha256', implode('|', [
                    $bankAccountId, $t['posting_date'], $t['amount'], $t['description'], $t['balance_after']
                ]));

                $insertStmt->execute([
                    $importId, $bankAccountId, $fingerprint, $t['posting_date'], $t['transaction_date'],
                    $t['description'], $t['original_description'], $t['bank_parent_category'], $t['bank_category'],
                    $t['money_in'], $t['money_out'], $t['fee'], $t['amount'], $t['balance_after']
                ]);

                if ($insertStmt->rowCount() > 0) {
                    $inserted++;
                } else {
                    $skippedDuplicates++;
                }
            }

            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            echo Response::error('Import failed: ' . $e->getMessage(), 500);
            return;
        }

        $this->audit->logCreate('AccountingImport', $importId, [
            'bank' => $bank, 'account_number' => $accountNumber, 'filename' => $originalName,
            'inserted' => $inserted, 'skipped_duplicates' => $skippedDuplicates
        ]);

        http_response_code(201);
        echo Response::success([
            'import_id' => $importId,
            'bank' => $bank,
            'account_number' => $accountNumber,
            'total_rows_in_file' => count($parsed['transactions']),
            'inserted' => $inserted,
            'skipped_duplicates' => $skippedDuplicates,
        ], 'Statement imported', 201);
    }

    private function list() {
        $stmt = $this->pdo->query("
            SELECT ai.*, ba.bank, ba.account_number, ba.nickname
            FROM accounting_imports ai
            JOIN accounting_bank_accounts ba ON ai.bank_account_id = ba.id
            ORDER BY ai.imported_at DESC
        ");
        echo Response::success($stmt->fetchAll());
    }

    private function get($id) {
        $stmt = $this->pdo->prepare("
            SELECT ai.*, ba.bank, ba.account_number, ba.nickname
            FROM accounting_imports ai
            JOIN accounting_bank_accounts ba ON ai.bank_account_id = ba.id
            WHERE ai.id = ?
        ");
        $stmt->execute([$id]);
        $import = $stmt->fetch();
        if (!$import) { echo Response::error('Import not found', 404); return; }
        echo Response::success($import);
    }

    private function transactions($importId) {
        $stmt = $this->pdo->prepare("
            SELECT * FROM accounting_transactions WHERE import_id = ? AND deleted_at IS NULL
            ORDER BY posting_date ASC, id ASC
        ");
        $stmt->execute([$importId]);
        echo Response::success($stmt->fetchAll());
    }

    private function getOrCreateBankAccount($bank, $accountNumber, $nickname) {
        $stmt = $this->pdo->prepare("SELECT id FROM accounting_bank_accounts WHERE bank = ? AND account_number = ?");
        $stmt->execute([$bank, $accountNumber]);
        $row = $stmt->fetch();
        if ($row) return $row['id'];

        $insert = $this->pdo->prepare("INSERT INTO accounting_bank_accounts (bank, account_number, nickname) VALUES (?, ?, ?)");
        $insert->execute([$bank, $accountNumber, $nickname]);
        return $this->pdo->lastInsertId();
    }
}
