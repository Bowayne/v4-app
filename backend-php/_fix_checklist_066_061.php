<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);
// One-off data fix (requested directly, confirmed with user before running):
// - CL-000066 (MacBook Air, already Cool_Ninja's) is soft-deleted -- it was blocking the
//   number CL-000066 that the newer Lenovo scan should have gotten. checklist_number has a
//   table-wide UNIQUE constraint that ignores deleted_at, so the old row's number also has to
//   be renamed out of the way (not just soft-deleted) before CL-069166 can take it.
// - CL-069166 (Lenovo ThinkCentre M700, stock 0015104, unlinked) is renumbered to CL-000066
//   and linked to Cool_Ninja (customer_id 2).
// - CL-000061 (Lenovo ThinkCentre M700, stock 0015102, unlinked) is linked to Cool_Ninja too.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/utils/AuditLogger.php';

$audit = new AuditLogger($pdo, null);
$result = [];

// Find the old CL-000066 by id (66, from prior run) rather than by number, since it may
// already have been soft-deleted (and, on a second run, may already be renamed too).
$stmt = $pdo->prepare("SELECT * FROM checklists WHERE id = 66");
$stmt->execute();
$oldSixtySix = $stmt->fetch(PDO::FETCH_ASSOC);
if ($oldSixtySix && $oldSixtySix['checklist_number'] === 'CL-000066') {
    $freedNumber = 'CL-000066-OLD-' . $oldSixtySix['id'];
    $pdo->prepare("UPDATE checklists SET checklist_number = ?, deleted_at = COALESCE(deleted_at, NOW()) WHERE id = ?")
        ->execute([$freedNumber, $oldSixtySix['id']]);
    $audit->logUpdate('Checklist', $oldSixtySix['id'], ['checklist_number' => 'CL-000066'], ['checklist_number' => $freedNumber, 'deleted_at' => 'now']);
    $result['freed_old_CL-000066_id'] = $oldSixtySix['id'];
} else {
    $result['freed_old_CL-000066_id'] = $oldSixtySix ? 'already_renamed:' . $oldSixtySix['checklist_number'] : 'not_found';
}

$stmt = $pdo->prepare("SELECT * FROM checklists WHERE checklist_number = 'CL-069166' AND deleted_at IS NULL");
$stmt->execute();
$lenovo66 = $stmt->fetch(PDO::FETCH_ASSOC);
if ($lenovo66) {
    $pdo->prepare("UPDATE checklists SET checklist_number = 'CL-000066', customer_id = 2 WHERE id = ?")->execute([$lenovo66['id']]);
    $audit->logUpdate('Checklist', $lenovo66['id'], ['checklist_number' => $lenovo66['checklist_number'], 'customer_id' => $lenovo66['customer_id']], ['checklist_number' => 'CL-000066', 'customer_id' => 2]);
    $result['renumbered_id'] = $lenovo66['id'];
} else {
    $result['renumbered_id'] = null;
}

$stmt = $pdo->prepare("SELECT * FROM checklists WHERE checklist_number = 'CL-000061' AND deleted_at IS NULL");
$stmt->execute();
$c61 = $stmt->fetch(PDO::FETCH_ASSOC);
if ($c61) {
    $pdo->prepare("UPDATE checklists SET customer_id = 2 WHERE id = ?")->execute([$c61['id']]);
    $audit->logUpdate('Checklist', $c61['id'], ['customer_id' => $c61['customer_id']], ['customer_id' => 2]);
    $result['linked_CL-000061_id'] = $c61['id'];
} else {
    $result['linked_CL-000061_id'] = null;
}

echo json_encode(['success' => true, 'result' => $result]);
