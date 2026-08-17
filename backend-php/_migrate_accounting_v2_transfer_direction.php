<?php
// One-time fix, Accounting AI (2026-08-09): the FNB "Debit Gold Business" account was
// never flagged is_business=1 (the column existed since Phase 2 but nothing set it), so
// the new directional loan-transfer classifier had no way to tell which side of a
// Capitec<->FNB "loan" pair is the business. Sets it now, then resets the 96
// transactions already linked by the OLD (non-directional) transfer detector so they get
// reprocessed by the fixed logic on the next classifier run. Only resets transfer-linking
// fields, not any manual classification (none of these are classification_source='manual').
require_once __DIR__ . '/config/database.php';

$pdo->prepare("UPDATE accounting_bank_accounts SET is_business = 1 WHERE bank = 'fnb' AND account_number = '62820863290'")->execute();

$reset = $pdo->prepare("
    UPDATE accounting_transactions
    SET is_internal_transfer = 0, linked_transaction_id = NULL
    WHERE is_internal_transfer = 1 AND classification_source = 'rule'
");
$reset->execute();
$resetCount = $reset->rowCount();

echo json_encode(['success' => true, 'message' => "FNB account flagged is_business=1; reset $resetCount previously-linked transfer transactions for reprocessing"]);
