<?php
// One-time fix (2026-08-14): the per-row import fingerprint (bank_account_id + posting_date +
// amount + description + balance_after) hashes the RAW description text. FNB's CSV export
// pads the description field to a fixed width with internal spaces, and that padding is not
// stable between exports of the same account -- a later re-export of the FNB Business Credit
// Card (479081******4000) came back with different internal spacing than the original import,
// so the fingerprint didn't match and 144 already-imported transactions got inserted a second
// time under a new import_id, double-counting ~R157k across the classified totals.
//
// Confirmed by cross-referencing (bank_account_id, posting_date, amount, whitespace-normalized
// description): 144 of import_id=7's 150 rows exactly match an existing import_id=6 row. Before
// running this, the classification on the 4 duplicate rows that had *better* classification
// than their import_id=6 twin (3x manually-classified PayGate*Emisha, 1x 1BB TO COVER COSTS)
// was already copied onto the twin via the bulk-classify API. This script only soft-deletes
// the 144 confirmed duplicate import_id=7 rows -- it does not touch any other transaction.
require_once __DIR__ . '/config/database.php';

$duplicateIds = [1345, 1344, 1342, 1343, 1341, 1340, 1339, 1338, 1337, 1336, 1330, 1329, 1335, 1334,
    1333, 1332, 1328, 1327, 1331, 1326, 1325, 1324, 1323, 1322, 1317, 1316, 1321, 1320, 1319, 1318,
    1315, 1314, 1310, 1305, 1313, 1312, 1311, 1309, 1308, 1307, 1306, 1301, 1300, 1304, 1296, 1303,
    1299, 1298, 1295, 1294, 1290, 1289, 1288, 1297, 1293, 1292, 1291, 1287, 1286, 1285, 1284, 1283,
    1279, 1282, 1281, 1278, 1277, 1276, 1275, 1273, 1272, 1274, 1271, 1270, 1269, 1268, 1267, 1266,
    1265, 1264, 1263, 1262, 1261, 1259, 1260, 1258, 1255, 1250, 1249, 1257, 1256, 1254, 1253, 1252,
    1251, 1248, 1247, 1246, 1245, 1244, 1243, 1242, 1241, 1240, 1239, 1238, 1237, 1236, 1234, 1233,
    1232, 1231, 1230, 1229, 1227, 1226, 1225, 1224, 1221, 1220, 1228, 1217, 1223, 1219, 1218, 1222,
    1216, 1215, 1214, 1212, 1211, 1209, 1208, 1207, 1210, 1206, 1205, 1204, 1203, 1202, 1201, 1200,
    1199, 1198];

$placeholders = implode(',', array_fill(0, count($duplicateIds), '?'));
// Belt-and-braces: only ever deletes rows that really are import_id=7 AND not already deleted,
// so re-running this script (or running it against a DB state that doesn't match assumptions
// above) is a safe no-op rather than a blind mass-delete.
$stmt = $pdo->prepare("
    UPDATE accounting_transactions
    SET deleted_at = NOW()
    WHERE id IN ($placeholders) AND import_id = 7 AND deleted_at IS NULL
");
$stmt->execute($duplicateIds);

echo json_encode(['success' => true, 'message' => "Soft-deleted {$stmt->rowCount()} duplicate transactions from import_id=7"]);
