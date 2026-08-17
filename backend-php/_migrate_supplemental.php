<?php
require_once __DIR__ . '/config/database.php';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS checklist_supplemental_items (
        id INT PRIMARY KEY AUTO_INCREMENT,
        customer_id INT NOT NULL,
        category ENUM('non_repair','presumed_returned') NOT NULL,
        ref_code VARCHAR(20),
        stock_code VARCHAR(50),
        description TEXT,
        serial VARCHAR(100),
        issue TEXT,
        quote DECIMAL(10,2) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    )
");

// One-time import of Cool_Ninja's existing "page 2" (Non-Repairs / Won't Power On) and
// "page 3" (Presumed Returned) data from the checklist_summary_000_100.html manual stores.
$existing = $pdo->query("SELECT COUNT(*) c FROM checklist_supplemental_items WHERE customer_id = 2")->fetch()['c'];
if ($existing > 0) {
    echo json_encode(['already_imported' => true, 'existing_count' => $existing]);
    exit;
}

$nonRepair = [
    ['067','0013713','HP 15 - I5 11GEN - 256GB SSD - 8GB MEM','—','BIOS LOCKED ON SYSTEM - NOT BOOTABLE - ADVANCED MOTHERBOARD REPAIR AND PROGRAMMING',650],
    ['068','30009782','DELL 14 LATITUDE - 17 7GEN - 500GB HDD - 8GB MEM','—','CHARGING PORT BROKEN',450],
    ['050','30009626','DELL INSPIRON 5570 - I5 6GEN - 16GB MEM - 500GB HDD','30V6R72','DOES NOT POWER ON',650],
    ['034','30008953','DELL 14" LATITUDE 5440 - I7 11GEN - 16GB MEM - 256GB SSD','27VCK34','NO DISPLAY - FAN ONLY SPINS - MOTHERBOARD REPAIR',650],
    ['005','10015432','LENOVO 10.1" - INTEL ATOM X5 Z8350 - 4GB MEM - 64GB EMMC SSD','P201HVUL','NOT POWERING ON - MOTHERBOARD REPAIR',650],
    ['008','10014871','LENOVO 15.6" IDEAPAD 100 - I5 5GEN - 4GB MEM- 1TB HDD','PF0K0M8S','CHARGER PORT BROKEN',450],
    ['027','70000149','HP 15.6" NOTEBOOK 255 G6 - AMD A6-9220 - 8GB MEM - 500GB HDD','CND9033SMT','SWITCHIN ON AND OFF REPEATEDLY - MOTHERBOARD REPAIR',650],
    ['055','10014104',"ACER 15.6' ASPIRE 3 - INTEL CELERON N3060 - 4GB MEM - 500GB HDD",'NXMZ8EA02638027ED6600','STUTTERS AND RANDOMLY SHUTS DOWN - MOTHERBOARD REPAIR',650],
    ['041','10015007','HP 15.6 PROBOOK 450 - I5 4GEN - 8GB MEM - 1TB HDD','3CD4190F6J','RESTARTS OVER AND OVER - HARDDRIVE "500GB" REPLACEMENT REQUIRED - CLEAN WIN INSTALL INCLUDED',650],
    ['033','10015335','ACER 15.6 ASPIRE 3 - INTEL CELERON N3350 - 4GB MEM - 500GB HDD','NXGNTEA00874611C807600','BIOS LOCKED - ADVANCED BOARD REPAIR',650],
];

$presumedReturned = [
    ['011','30009647'],
    ['058','30009655'],
    ['049','30009666'],
    ['015','30009693'],
    ['057','10015556'],
    ['022','10015560'],
    ['010','30009500'],
    ['051','30009602'],
    ['013','10014930'],
    ['053','10015238'],
    ['052','10015335'],
    ['046','10015508'],
];

$ins = $pdo->prepare("
    INSERT INTO checklist_supplemental_items
        (customer_id, category, ref_code, stock_code, description, serial, issue, quote)
    VALUES (2, ?, ?, ?, ?, ?, ?, ?)
");

foreach ($nonRepair as $row) {
    $ins->execute(['non_repair', $row[0], $row[1], $row[2], $row[3], $row[4], $row[5]]);
}
foreach ($presumedReturned as $row) {
    $ins->execute(['presumed_returned', $row[0], $row[1], null, null, null, null]);
}

echo json_encode([
    'created_table' => true,
    'non_repair_imported' => count($nonRepair),
    'presumed_returned_imported' => count($presumedReturned),
]);
