<?php
// The real 41-point manual checklist BurnSpec/BurnMaxSpec actually asks, grouped and
// colored exactly as V3's checklist-v3-renderer.js does. Pulled verbatim from
// BurnSpecsV3/burnspecs-v3.ps1 (Ask-Manual's $items list) and checklist-v3-renderer.js's
// GROUPS constant, so V4's display matches production BurnSpec output exactly rather
// than guessing at a generic layout. Items not found here (older tool versions, or
// future additions) are shown in a catch-all "Other" group so nothing is ever hidden.
class ChecklistGroups {
    const GROUPS = [
        ['title' => 'SETUP & SOFTWARE', 'color' => '#0ea5e9', 'items' => [
            'Are all drivers installed',
            'Are dedicated GPU drivers installed (if any)',
            'Basic software installed (office suite, PDF reader, VLC, 7-Zip)',
            'Is system restore point created',
        ]],
        ['title' => 'POWER & CHARGING', 'color' => '#f59e0b', 'items' => [
            'Power button working and in good shape',
            'Laptop charging (even if battery is bad)',
            'Charging port in good condition and working',
            'Charger included',
            'CMOS battery voltage good',
        ]],
        ['title' => 'DISPLAY & VIDEO', 'color' => '#8b5cf6', 'items' => [
            'Screen working and displaying correctly',
            'Screen free of pressure spots, backlight bleeding, mura, or keyboard imprints',
            'Bezel free of cracks, loose trim, or marks',
            'Screen flex/tap test (open, close, press top of lid for cracks, flicker or loose cable)',
            'HDMI / VGA / other display outputs working',
            'Discrete GPU (dGPU) stability tested (if any)',
        ]],
        ['title' => 'COOLING & PERFORMANCE', 'color' => '#ef4444', 'items' => [
            'CPU stability tested for errors and heating issues',
            'Is CPU fan spinning and quiet',
        ]],
        // Not in V3's original list — added per explicit request: RAM/storage previously
        // only got a health reading when BurnSpec's auto-scan supplied SMART data; this
        // gives technicians a manual Pass/Fail/N/A for the no-scan-tool case too.
        ['title' => 'MEMORY & STORAGE', 'color' => '#14b8a6', 'items' => [
            'RAM tested and stable (no errors)',
            'Storage/Disk tested and healthy (SMART check)',
        ]],
        ['title' => 'INPUT DEVICES', 'color' => '#06b6d4', 'items' => [
            'All keyboard keys working',
            'Keyboard backlight working (if equipped)',
            'Trackpad working smoothly',
            'Fingerprint reader working (if equipped)',
        ]],
        ['title' => 'PORTS & CONNECTIVITY', 'color' => '#3b82f6', 'items' => [
            'Is Wi-Fi working',
            'Do all USB-A ports work',
            'Do all USB-C ports work (if any)',
            'Ethernet port working (if any)',
            'Does SD card reader work',
            'Is Bluetooth working',
            'Kensington lock slot present (if equipped)',
            'Do other ports work (Thunderbolt, eSATA, Smart Card, NFC, ExpressCard)',
        ]],
        ['title' => 'AUDIO & MULTIMEDIA', 'color' => '#ec4899', 'items' => [
            'Are speakers working and clear',
            'Is headphone jack working',
            'Is microphone working',
            'Is webcam working',
            'Does DVD drive work (if any)',
        ]],
        ['title' => 'BIOS & PHYSICAL CONDITION', 'color' => '#f97316', 'items' => [
            'BIOS password unlocked (no lock set)',
            'Are hinges tight and smooth',
            'Housing/palmrest free of discoloration, cracks, scuff marks or broken pieces',
            'All screws and rubber feet present',
            'No visible liquid damage or corrosion (if opened)',
            'No burnt components or black markings on/around motherboard (if opened)',
            'No signs of previous repair attempts (if opened)',
            'Basic wipe down and cleaning of exterior done',
        ]],
    ];

    // Splits a flat {question: answer} map into the known groups (in question order),
    // plus a final "Other" bucket for anything not recognized.
    public static function groupItems($checklistItems) {
        $remaining = (array)$checklistItems;
        $grouped = [];

        foreach (self::GROUPS as $group) {
            $rows = [];
            foreach ($group['items'] as $question) {
                if (array_key_exists($question, $remaining)) {
                    $rows[] = ['question' => $question, 'answer' => $remaining[$question]];
                    unset($remaining[$question]);
                }
            }
            if ($rows) {
                $grouped[] = ['title' => $group['title'], 'color' => $group['color'], 'rows' => $rows];
            }
        }

        if ($remaining) {
            $rows = [];
            foreach ($remaining as $question => $answer) {
                $rows[] = ['question' => $question, 'answer' => $answer];
            }
            $grouped[] = ['title' => 'Other', 'color' => '#6b7280', 'rows' => $rows];
        }

        return $grouped;
    }
}
?>
