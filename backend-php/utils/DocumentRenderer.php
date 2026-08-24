<?php
require_once __DIR__ . '/DocumentTheme.php';
require_once __DIR__ . '/SimplePdf.php';
require_once __DIR__ . '/ChecklistGroups.php';
require_once __DIR__ . '/IssueTranslator.php';

// Shared HTML/text/PDF rendering for quotes and invoices. Two templates in one:
// job-linked documents show the device/job section, standalone "general" documents
// (office equipment, call-outs, anything not tied to a repair job) don't.
class DocumentRenderer {

    // Checklist issue prices come from BurnMacSpec/BurnSpec scans as strings like "R150" or
    // a range like "R1000-R1500" (see STANDARD_PRICE conventions in the V3 checklist import
    // workflow) — a bare (float) cast on those returns 0 since they don't start with a digit.
    // Format cleanly-numeric prices as currency; pass anything else (ranges, "no price") through
    // as-is rather than collapsing it to "R 0.00".
    private static function formatIssuePrice($price) {
        if ($price === null || $price === '') return '-';
        $price = trim((string)$price);
        $stripped = preg_replace('/^R\s*/i', '', $price);
        if (is_numeric($stripped)) return 'R ' . number_format((float)$stripped, 2);
        return $price;
    }

    // Real Burn Computers banking details (matches V3's defaults) — surfaced on
    // every invoice/quote so customers know how to pay / what a quote implies.
    const BANK = [
        'bank_name' => 'FNB',
        'account_holder' => 'BOWBELLITY 2019/372522/07 trading as Burn Computers',
        'account_number' => '62820863290',
        'branch_code' => '250655',
    ];

    // Shop-level contact details for the fault report letter's signature block (see
    // faultReportPdf) -- the signatory name itself comes from the report's own
    // technician_name field, not hardcoded here, since any technician can sign a report.
    const CONTACT = [
        'phone' => '+27 61 230 2282',
        'email' => 'bow@burncomputers.co.za',
        'company_reg' => '2019/372522/07',
    ];

    // Kept visually and textually SEPARATE from the general disclaimer below, per explicit
    // instruction -- this is the one clause that must stand out on its own, not be buried in
    // the fine print. Wording matches the frontend's own copy of this same clause
    // (frontend/src/pages/PortalJobDetailPage.tsx's DATA_LOSS_DISCLAIMER) so it reads
    // identically wherever a customer sees it.
    const DATA_LOSS_DISCLAIMER = 'Burn Computers is not responsible for any client data or data loss during any '
        . 'repair, diagnostic, software work, reload, upgrade or data transfer. Customers must keep their own '
        . 'backups before work begins. By approving a repair (or accepting this document), you agree to this and '
        . 'the rest of our disclaimer.';

    const DISCLAIMER_COMMON = 'Devices not collected within 90 days after notification may attract storage fees. '
        . 'Warranty covers only the parts and work listed on this document and excludes liquid damage, power '
        . 'surge, physical damage, misuse and unrelated faults.';

    const DISCLAIMER_BY_TYPE = [
        'invoice' => 'Payment confirms acceptance of the supplied goods and services. All goods remain the '
            . 'property of Burn Computers until paid in full. No returns on specially ordered parts, software, '
            . 'licenses or electrical items unless approved in writing.',
        'quote' => 'Quotes are estimates based on the information available at the time and may change if '
            . 'further faults are found. See the validity period stated above. Repairs continue only after '
            . 'approval; diagnostic fees may still apply if a quote is declined.',
        'delivery' => 'By signing or accepting this delivery note the customer confirms that the listed goods '
            . 'were received in the stated condition.',
        'fault_report' => 'This report reflects the technician\'s assessment based on visual inspection and '
            . 'diagnostic testing available at the time of assessment. It is provided in good faith to assist '
            . 'with insurance or third-party claims and does not constitute a legal or engineering certification.',
        'checklist' => 'Checklist results are based on visible tests completed at the time of inspection. '
            . 'Intermittent faults, hidden liquid damage, board-level faults and battery runtime can vary under load.',
        'job' => 'This job card reflects the device and fault information on record at intake. Final findings, '
            . 'pricing and repairs are confirmed via the quote and/or invoice for this job.',
        'statement' => 'This statement reflects invoiced amounts and payments on record as of the date shown '
            . 'above. Void and draft invoices are excluded. Please contact us if any discrepancy is found.',
    ];

    private static function disclaimerText($docType) {
        return (self::DISCLAIMER_BY_TYPE[$docType] ?? '') . ' ' . self::DISCLAIMER_COMMON;
    }

    // Highlighted, standalone box -- deliberately styled differently (amber, bordered) from
    // the plain-text general Disclaimer/Banking footer so it can't be mistaken for fine print.
    private static function dataLossDisclaimerHtml() {
        return "<div style='margin-top:20px;padding:12px;background:#fef3c7;border:1px solid #f59e0b;border-radius:6px;font-size:12px;color:#78350f;'>"
            . "<strong>Data &amp; Liability Disclaimer:</strong> " . htmlspecialchars(self::DATA_LOSS_DISCLAIMER)
            . "</div>";
    }

    private static function dataLossDisclaimerTextLines() {
        return ['DATA & LIABILITY DISCLAIMER: ' . self::DATA_LOSS_DISCLAIMER, ''];
    }

    // Draws the highlighted amber box at a fixed position near the footer and returns unchanged --
    // the existing Disclaimer/Banking footer below it already starts at a fixed y (760) on
    // every document type, so this just needs to sit cleanly above that without colliding
    // with main content (which already truncates itself well above this point everywhere).
    // Returns the y-coordinate of the box's bottom edge (plus a small margin) so callers can
    // position the footer below it instead of at a hardcoded y that can collide with the box
    // when its wrapped text runs to more lines than the old fixed footer position assumed.
    private static function renderDataLossBoxPdf($pdf, $boxTop = 710) {
        $lines = explode("\n", wordwrap(self::DATA_LOSS_DISCLAIMER, 95, "\n", true));
        $boxHeight = 12 + count($lines) * 9;
        $pdf->setFillColor(254, 243, 199);
        $pdf->rect(40, $boxTop, 515, $boxHeight);
        $pdf->setTextColor(120, 53, 15);
        $pdf->text(46, $boxTop + 11, 'DATA & LIABILITY DISCLAIMER', 8, true);
        $ly = $boxTop + 22;
        foreach ($lines as $line) {
            $pdf->text(46, $ly, $line, 7);
            $ly += 9;
        }
        $pdf->setTextColor(0, 0, 0);
        return $boxTop + $boxHeight + 8;
    }

    // Draws a bright red "CUSTOMER NEGLIGENCE" warning banner at the top of the content area.
    // Returns the y position after the box so content can continue below it.
    private static function renderNegligenceBoxPdf($pdf, $y) {
        $pdf->setFillColor(254, 226, 226);
        $pdf->rect(40, $y, 515, 28);
        $pdf->setTextColor(185, 28, 28);
        $pdf->text(46, $y + 11, '⚠ CUSTOMER NEGLIGENCE', 10, true);
        $pdf->text(46, $y + 23, 'This fault / damage is attributed to customer negligence. Standard warranty exclusions apply.', 8);
        $pdf->setTextColor(0, 0, 0);
        return $y + 38;
    }

    // ---- Shared PDF "chrome" -- header / info panel / section labels / footer boxes are
    // built from these same primitives on every document type (invoice, quote, job card,
    // checklist, delivery note, fault report, statement) so they all read as one consistent,
    // professional template family instead of each type having its own bespoke layout.

    // Logo + colored accent bar + title. Returns the theme's [r,g,b] for callers that need
    // the same color further down the page (e.g. the line-items table header).
    private static function renderHeaderPdf($pdf, $docType, $titleText, $logoWidth = 140) {
        $theme = DocumentTheme::get($docType);
        [$r, $g, $b] = $theme['color'];
        $pdf->setLogo(DocumentTheme::logoPath($docType), 40, 15, $logoWidth);
        $pdf->setFillColor($r, $g, $b);
        $pdf->rect(0, 86, 595.28, 4);
        $pdf->setTextColor($r, $g, $b);
        $pdf->text(230, 45, $titleText, 16, true);
        $pdf->setTextColor(80, 80, 80);
        $pdf->text(230, 65, 'Burn Computers', 10);
        $pdf->setTextColor(0, 0, 0);
        return [$r, $g, $b];
    }

    // Flat light-gray info panel with up to 4 evenly-spaced label/value columns just below
    // the header -- e.g. Customer / Date / Due Date / Status. $columns items look like
    // ['label' => 'Status', 'value' => 'Paid', 'color' => [r,g,b] (optional)].
    private static function renderInfoPanelPdf($pdf, $y, $columns) {
        $n = max(count($columns), 1);
        $colWidth = 491 / $n;
        $wrapLimit = $n <= 3 ? 30 : 22;

        $formattedCols = [];
        $maxLines = 1;
        foreach ($columns as $col) {
            $val = (string)($col['value'] ?? '');
            $lines = explode("\n", wordwrap($val, $wrapLimit, "\n", true));
            if (count($lines) > $maxLines) {
                $maxLines = count($lines);
            }
            $formattedCols[] = [
                'label' => $col['label'],
                'lines' => $lines,
                'color' => $col['color'] ?? null,
            ];
        }

        $lineHeight = 12;
        $boxHeight = 36 + ($maxLines * $lineHeight);
        $pdf->setFillColor(245, 245, 247);
        $pdf->rect(40, $y, 515, $boxHeight);

        foreach ($formattedCols as $i => $col) {
            $cx = 52 + $i * $colWidth;
            $pdf->setTextColor(130, 130, 130);
            $pdf->text($cx, $y + 15, strtoupper($col['label']), 8, true);
            [$vr, $vg, $vb] = $col['color'] ?? [20, 20, 20];
            $pdf->setTextColor($vr, $vg, $vb);
            $ly = $y + 30;
            foreach ($col['lines'] as $line) {
                $pdf->text($cx, $ly, $line, 9, true);
                $ly += $lineHeight;
            }
        }
        $pdf->setTextColor(0, 0, 0);
        return $y + $boxHeight + 16;
    }

    // First non-blank value found trying each key in turn -- lets renderCustomerBlockPdf accept
    // both a joined document row (customer_name, customer_billing_address, ...) and a raw
    // customers-table row (name, billing_address, ...) without every call site normalizing keys.
    private static function firstValue($arr, $keys) {
        foreach ($keys as $key) {
            $v = trim((string)($arr[$key] ?? ''));
            if ($v !== '') return $v;
        }
        return '';
    }

    // Customer name/address/VAT/reg number, on its own full-width block above the compact
    // info-panel columns (Date/Status/etc.) -- pulled out of that grid entirely so a long
    // company name (routine in this business -- branch accounts like
    // "Cash_Crusaders_Fichardtpark", or "Smith_Maarsing_Optopmetrists") never has to wrap
    // inside a cramped ~120pt column and collide with the column next to it. Every field but
    // the name is optional and simply omitted when blank/absent on that customer.
    private static function renderCustomerBlockPdf($pdf, $y, $doc) {
        $name = self::firstValue($doc, ['customer_name', 'name']);
        // Skip the whole block rather than print an empty gray box -- e.g. a walk-in
        // disclaimer/consent form signed before any customer record exists yet.
        if ($name === '') return $y;
        $addressParts = array_filter([
            self::firstValue($doc, ['customer_billing_address', 'billing_address']),
            self::firstValue($doc, ['customer_city', 'city']),
            self::firstValue($doc, ['customer_postal_code', 'postal_code']),
            self::firstValue($doc, ['customer_country', 'country']),
        ], fn($p) => $p !== '');
        $address = implode(', ', $addressParts);

        $regParts = [];
        $vat = self::firstValue($doc, ['customer_vat_number', 'vat_number']);
        $reg = self::firstValue($doc, ['customer_company_registration_number', 'company_registration_number']);
        if ($vat !== '') $regParts[] = "VAT: $vat";
        if ($reg !== '') $regParts[] = "Reg: $reg";
        $regLine = implode('   ', $regParts);

        $pdf->setFillColor(245, 245, 247);
        $nameLines = explode("\n", wordwrap($name, 70, "\n", true));
        $addressLines = $address !== '' ? explode("\n", wordwrap($address, 90, "\n", true)) : [];
        $extraLines = ($regLine !== '' ? 1 : 0) + count($addressLines);
        $boxHeight = 34 + (count($nameLines) - 1) * 15 + $extraLines * 12;
        $pdf->rect(40, $y, 515, $boxHeight);

        $pdf->setTextColor(130, 130, 130);
        $pdf->text(52, $y + 15, 'CUSTOMER', 8, true);
        $ly = $y + 31;
        $pdf->setTextColor(20, 20, 20);
        foreach ($nameLines as $line) {
            $pdf->text(52, $ly, $line, 13, true);
            $ly += 15;
        }
        $pdf->setTextColor(90, 90, 90);
        foreach ($addressLines as $line) {
            $pdf->text(52, $ly, $line, 9);
            $ly += 12;
        }
        if ($regLine !== '') {
            $pdf->text(52, $ly, $regLine, 9);
            $ly += 12;
        }
        $pdf->setTextColor(0, 0, 0);
        return $y + $boxHeight + 12;
    }

    // Small-caps gray section title with a thin divider underneath -- "SUBJECT", "DEVICE &
    // JOB DETAILS", "LINE ITEMS", etc. Returns the y to start drawing section content at.
    private static function renderSectionLabelPdf($pdf, $y, $label) {
        $pdf->setTextColor(130, 130, 130);
        $pdf->text(40, $y, strtoupper($label), 8, true);
        $y += 6;
        $pdf->setFillColor(225, 225, 225);
        $pdf->rect(40, $y, 515, 1);
        $pdf->setTextColor(0, 0, 0);
        return $y + 14;
    }

    // One label/value detail row (e.g. "DEVICE" / "Dell Latitude 5430 (S/N: ...)") with a
    // thin divider below it, wrapping long values onto extra lines. Returns the next y.
    private static function renderDetailRowPdf($pdf, $y, $label, $value) {
        $pdf->setTextColor(120, 120, 120);
        $pdf->text(46, $y, strtoupper($label), 9, true);
        $pdf->setTextColor(0, 0, 0);
        $lines = explode("\n", wordwrap((string)$value, 58, "\n", true));
        $pdf->text(190, $y, $lines[0], 9);
        $y += 14;
        for ($i = 1; $i < count($lines); $i++) {
            $pdf->text(190, $y, $lines[$i], 9);
            $y += 12;
        }
        $pdf->setFillColor(235, 235, 235);
        $pdf->rect(40, $y, 515, 1);
        return $y + 12;
    }

    // Bank & Payment Details boxed section -- same flat gray-box style as the info panel,
    // two columns inside (Bank/Account Holder left, Account Number/Branch Code right).
    // Returns the y just below the box.
    private static function renderBankBoxPdf($pdf, $y) {
        $bank = self::BANK;
        $holderLines = explode("\n", wordwrap('Account Holder: ' . $bank['account_holder'], 38, "\n", true));
        $boxHeight = 22 + (1 + count($holderLines)) * 11;
        $pdf->setFillColor(245, 245, 247);
        $pdf->rect(40, $y, 515, $boxHeight);
        $pdf->setTextColor(130, 130, 130);
        $pdf->text(52, $y + 16, 'BANK & PAYMENT DETAILS', 8, true);
        $pdf->setTextColor(20, 20, 20);
        $leftY = $y + 32;
        $pdf->text(52, $leftY, 'Bank: ' . $bank['bank_name'], 9);
        $leftY += 12;
        foreach ($holderLines as $line) {
            $pdf->text(52, $leftY, $line, 9);
            $leftY += 11;
        }
        $rightY = $y + 32;
        $pdf->text(300, $rightY, 'Account Number: ' . $bank['account_number'], 9);
        $rightY += 12;
        $pdf->text(300, $rightY, 'Branch Code: ' . $bank['branch_code'], 9);
        $pdf->setTextColor(0, 0, 0);
        return $y + $boxHeight + 12;
    }

    // Single-paragraph Terms & Conditions -- deliberately plain/small and kept separate from
    // the highlighted Data & Liability box above it, which must stand out on its own.
    private static function renderTermsPdf($pdf, $y, $docType) {
        $pdf->setTextColor(130, 130, 130);
        $pdf->text(40, $y, 'TERMS & CONDITIONS', 8, true);
        $y += 10;
        $pdf->setTextColor(100, 100, 100);
        foreach (explode("\n", wordwrap(self::disclaimerText($docType), 100, "\n", true)) as $line) {
            $pdf->text(40, $y, $line, 7);
            $y += 9;
        }
        $pdf->setTextColor(0, 0, 0);
        return $y;
    }

    // "Sent" only ever meant "we emailed it" -- what actually matters on the document is
    // whether it's been paid, so invoices display it as "Unpaid" instead (frontend mirrors
    // this in lib/format.ts's invoiceStatusLabel). Underlying DB value stays 'sent'.
    private static function invoiceStatusLabel($status) {
        if ($status === 'sent') return 'Unpaid';
        return ucfirst(str_replace('_', ' ', $status));
    }

    // Consistent status-text coloring across every document type's info panel.
    private static function statusColorPdf($status) {
        $s = strtolower((string)$status);
        if (in_array($s, ['paid', 'approved', 'converted', 'completed', 'fix'], true)) return [22, 163, 74];
        if (in_array($s, ['void', 'declined', 'no-fix'], true)) return [220, 38, 38];
        if ($s === 'draft' || $s === '') return [107, 114, 128];
        return [217, 119, 6];
    }

    // Anchors the Bank/Data-loss/Terms footer block near the bottom of the page for a
    // consistent look regardless of how short the main content is, but pushes to a fresh
    // page if what's already on the page would leave too little room for it.
    // $reserve is how much vertical space the footer content actually needs below the anchor
    // -- default 210pt covers the Bank box (~76) + Data-loss box (~54) + Terms paragraph (~60)
    // used by invoice/quote/job-card/statement footers. Fault reports have no Bank box (pass
    // ~150 from faultReportPdf) so they get real headroom back instead of paginating early.
    private static function footerAnchorPdf($pdf, $y, $reserve = 210) {
        // Floor lowered from 606 to 590 (2026-08-13) -- on a short document the footer block's
        // last line was landing only ~24pt above the page's bottom edge, comfortable on-screen
        // but tight enough to risk clipping on some printers' non-printable margin.
        $anchored = max($y + 20, 590);
        if ($anchored + $reserve > 835) {
            $pdf->newPage();
            return 50;
        }
        return $anchored;
    }

    private static function hexToRgb($hex) {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    // Reads the technician's Pass/Fail/N/A answer for a specific manual checklist
    // question (used to surface a simple "RAM Health" line from the manual test item).
    private static function checklistAnswerFor($p, $question) {
        $items = (array)($p['checklist_items'] ?? []);
        return $items[$question] ?? null;
    }

    // Prefers actual SMART-derived health from an auto-scan; falls back to the
    // technician's manual "Storage/Disk tested and healthy" answer if no scan data.
    private static function storageHealthSummary($p) {
        $devices = (array)($p['storage_devices'] ?? []);
        if ($devices) {
            $healths = array_filter(array_map(fn($d) => $d['health'] ?? null, $devices));
            if ($healths) return implode(', ', array_unique($healths));
        }
        return self::checklistAnswerFor($p, 'Storage/Disk tested and healthy (SMART check)');
    }

    // $docType: 'invoice' | 'quote'
    // Groups a multi-option quote's line items by option_number, each group summed
    // independently -- shared by the html/text/pdf multi-option renderers below.
    private static function groupByOption($lineItems) {
        $groups = [];
        foreach ((array)$lineItems as $rawItem) {
            $item = self::normalizeLineItem($rawItem);
            $itemArr = (array)$rawItem;
            $opt = (int)($itemArr['option_number'] ?? 1);
            $groups[$opt][] = $item;
        }
        ksort($groups);
        return $groups;
    }

    private static function multiOptionQuoteHtml($doc, $lineItems) {
        $theme = DocumentTheme::get('quote');
        $color = $theme['hex'];
        $logoUrl = DocumentTheme::logoUrl('quote');
        $number = htmlspecialchars($doc['quote_number']);
        $customerName = htmlspecialchars($doc['customer_name'] ?? '');
        $groups = self::groupByOption($lineItems);

        $optionsHtml = '';
        foreach ($groups as $optionNumber => $items) {
            $rows = self::htmlRows($items);
            $subtotal = number_format(array_sum(array_column($items, 'amount')), 2);
            $optionsHtml .= "<h3 style='color:{$color};margin:20px 0 4px;'>Option {$optionNumber}</h3>"
                . "<table style='width:100%;border-collapse:collapse;'>"
                . "<thead><tr style='background:#f3f4f6;'><th style='text-align:left;padding:6px;'>Description</th>"
                . "<th style='text-align:right;padding:6px;'>Qty</th><th style='text-align:right;padding:6px;'>Rate</th>"
                . "<th style='text-align:right;padding:6px;'>Amount</th></tr></thead><tbody>{$rows}"
                . "<tr style='font-weight:bold;border-top:2px solid {$color};'><td colspan='3' style='text-align:right;padding:8px;'>Option {$optionNumber} Total</td>"
                . "<td style='text-align:right;padding:8px;'>R {$subtotal}</td></tr></tbody></table>";
        }

        $disclaimer = htmlspecialchars(self::disclaimerText('quote'));
        $dataLossBox = self::dataLossDisclaimerHtml();
        $bank = self::BANK;

        return <<<HTML
<div style="font-family:Arial,sans-serif;color:#222;max-width:600px;margin:0 auto;">
    <div style="border-bottom:4px solid {$color};padding-bottom:12px;margin-bottom:16px;">
        <img src="{$logoUrl}" alt="Burn Computers" style="max-height:60px;">
    </div>
    <h2 style="color:{$color};margin-top:0;">Quote {$number}</h2>
    <p>Hi {$customerName},</p>
    <p>This repair has more than one option. Please review each option below and let us know which one you'd like to go ahead with -- the total only applies once you've chosen.</p>
    {$optionsHtml}
    <p style="margin-top:24px;color:#666;font-size:13px;">Reply to this email to let us know which option you'd like, or approve/decline via your client portal.<br>Burn Computers</p>
    {$dataLossBox}
    <div style="margin-top:24px;padding-top:16px;border-top:1px solid #ddd;display:flex;gap:24px;font-size:11px;color:#777;">
        <div style="flex:1;"><strong>Disclaimer</strong><br>{$disclaimer}</div>
        <div style="flex:1;">
            <strong>Banking Details</strong><br>
            Bank: {$bank['bank_name']}<br>
            Account Holder: {$bank['account_holder']}<br>
            Account Number: {$bank['account_number']}<br>
            Branch Code: {$bank['branch_code']}
        </div>
    </div>
</div>
HTML;
    }

    private static function multiOptionQuoteText($doc, $lineItems) {
        $groups = self::groupByOption($lineItems);
        $lines = ["Quote {$doc['quote_number']}", '', "Hi " . ($doc['customer_name'] ?? '') . ',', '',
            "This repair has more than one option. Please let us know which one you'd like -- the total only applies once you've chosen.", ''];
        foreach ($groups as $optionNumber => $items) {
            $lines[] = "Option {$optionNumber}:";
            $subtotal = 0;
            foreach ($items as $item) {
                $amount = (float)($item['amount'] ?? ($item['qty'] * $item['rate']));
                $subtotal += $amount;
                $lines[] = "  - {$item['description']}: R " . number_format($amount, 2);
            }
            $lines[] = "  Option {$optionNumber} Total: R " . number_format($subtotal, 2);
            $lines[] = '';
        }
        $lines[] = 'Reply to this email to let us know which option you\'d like, or approve/decline via your client portal.';
        $lines[] = 'Burn Computers';
        $lines[] = '';
        $lines = array_merge($lines, self::dataLossDisclaimerTextLines());
        $lines[] = 'Disclaimer: ' . self::disclaimerText('quote');
        return implode("\n", $lines);
    }

    // One quote number, one page per option -- each page is laid out identically to a normal
    // single-option quote (header/info panel/line items/totals/bank/terms all repeated), just
    // scoped to that option's items, so printing/scrolling through the PDF reads as "here are
    // your N choices, each a complete quote" rather than one compressed multi-section summary.
    private static function multiOptionQuotePdf($doc, $lineItems) {
        $groups = self::groupByOption($lineItems);
        $optionCount = count($groups);
        $pdf = new SimplePdf();
        $isVat = !empty($doc['vat_enabled']);
        $docLabel = ($isVat ? '' : 'NON-VAT ') . strtoupper(DocumentTheme::get('quote')['label']);

        $first = true;
        foreach ($groups as $optionNumber => $items) {
            if (!$first) $pdf->newPage();
            $first = false;

            [$r, $g, $b] = self::renderHeaderPdf($pdf, 'quote', "$docLabel #{$doc['quote_number']}");

            $validUntil = date('Y-m-d', strtotime(($doc['created_at'] ?? 'now') . ' + ' . ($doc['validity_days'] ?? 30) . ' days'));
            $y = self::renderCustomerBlockPdf($pdf, 100, $doc);
            $y = self::renderInfoPanelPdf($pdf, $y, [
                ['label' => 'Date', 'value' => substr((string)($doc['created_at'] ?? ''), 0, 10)],
                ['label' => 'Valid Until', 'value' => $validUntil],
                ['label' => 'Option', 'value' => "$optionNumber of $optionCount", 'color' => [217, 119, 6]],
            ]);

            $pdf->text(40, $y, "This quote has $optionCount options -- this page covers Option $optionNumber only. Please let us know which one you'd like to go ahead with.", 9, true);
            $y += 20;

            $y = self::renderSectionLabelPdf($pdf, $y, "Option $optionNumber Line Items");

            $drawTableHeader = function () use ($pdf, $r, $g, $b, &$y) {
                $pdf->setFillColor($r, $g, $b);
                $pdf->rect(40, $y, 515, 20);
                $pdf->setTextColor(255, 255, 255);
                $pdf->text(46, $y + 14, '#', 9, true);
                $pdf->text(64, $y + 14, 'Description', 9, true);
                $pdf->text(340, $y + 14, 'Qty', 9, true);
                $pdf->text(400, $y + 14, 'Rate', 9, true);
                $pdf->text(480, $y + 14, 'Amount', 9, true);
                $y += 34;
                $pdf->setTextColor(0, 0, 0);
            };
            $drawTableHeader();

            $itemsBottomMargin = 770;
            $subtotal = 0.0;
            $idx = 0;
            foreach ($items as $item) {
                $idx++;
                $desc = (string)$item['description'];
                $qty = (string)$item['qty'];
                $rate = number_format((float)$item['rate'], 2);
                $amountFloat = (float)($item['amount'] ?? ($item['qty'] * $item['rate']));
                $amount = number_format($amountFloat, 2);
                $subtotal += $amountFloat;
                $rawLines = preg_split('/\r\n|\r|\n/', (string)$desc);
                $descLines = [];
                foreach ($rawLines as $rawLine) {
                    $rawLine = str_replace(["\xC2\xA0", "\u{00A0}", '&nbsp;'], ' ', $rawLine);
                    if (trim($rawLine) === '') {
                        $descLines[] = '';
                        continue;
                    }
                    foreach (explode("\n", wordwrap($rawLine, 40, "\n", false)) as $w) {
                        $descLines[] = $w;
                    }
                }
                if (empty($descLines)) $descLines = [''];
                $rowHeight = count($descLines) * 12 + 4;
                if ($y + $rowHeight > $itemsBottomMargin) {
                    $pdf->newPage();
                    $y = 50;
                    $drawTableHeader();
                }
                $pdf->text(46, $y, (string)$idx, 9);
                $pdf->text(340, $y, $qty, 9);
                $pdf->text(400, $y, "R $rate", 9);
                $pdf->text(480, $y, "R $amount", 9);
                foreach ($descLines as $line) {
                    $pdf->text(64, $y, $line, 9);
                    $y += 12;
                }
                $y += 4;
            }

            if ($y + 60 > 680) { $pdf->newPage(); $y = 50; }
            $y += 10;
            $pdf->line(40, $y, 555, $y);
            $y += 16;

            $pdf->text(400, $y, 'Sub Total:', 9, true);
            $pdf->text(480, $y, 'R ' . number_format($subtotal, 2), 9);
            $y += 16;

            // Same "whichever option is chosen" discount as EditQuotePage/resolveSelectedOption
            // -- a quote-level setting entered before the choice is known, shown here per page
            // as an estimate of what that option's final total would be if picked.
            $discountAmount = (float)($doc['discount_amount'] ?? 0);
            if ($doc['discount_type'] === 'percentage') {
                $discountAmount = ($subtotal * $discountAmount) / 100;
            }
            if ($discountAmount > 0) {
                $pdf->text(400, $y, 'Discount:', 9, true);
                $pdf->text(480, $y, '-R ' . number_format($discountAmount, 2), 9);
                $y += 16;
            }

            $optionTotal = $subtotal - $discountAmount;
            $pdf->setTextColor($r, $g, $b);
            $pdf->text(400, $y, 'Option Total:', 12, true);
            $pdf->text(480, $y, 'R ' . number_format($optionTotal, 2), 12, true);
            $pdf->setTextColor(0, 0, 0);
            $y += 20;

            $y = self::footerAnchorPdf($pdf, $y);
            $y = self::renderBankBoxPdf($pdf, $y);
            $y = self::renderDataLossBoxPdf($pdf, $y);
            $y += 10;
            self::renderTermsPdf($pdf, $y, 'quote');
        }

        return $pdf->output();
    }

    public static function html($doc, $lineItems, $docType) {
        if ($docType === 'quote' && $doc['total_amount'] === null) {
            return self::multiOptionQuoteHtml($doc, $lineItems);
        }
        $theme = DocumentTheme::get($docType);
        $isVat = !empty($doc['vat_enabled']);
        $isJobDoc = !empty($doc['job_id']);
        $docLabel = ($isVat ? '' : 'Non-VAT ') . $theme['label'];

        $number = $docType === 'invoice' ? $doc['invoice_number'] : $doc['quote_number'];
        $rows = self::htmlRows($lineItems);

        $customerName = htmlspecialchars($doc['customer_name'] ?? '');
        $number = htmlspecialchars($number);
        $total = number_format((float)$doc['total_amount'], 2);

        $discountRow = '';
        if ((float)($doc['discount_amount'] ?? 0) > 0) {
            $discount = number_format((float)$doc['discount_amount'], 2);
            $discountRow = "<tr><td colspan='3' style='text-align:right;padding:4px;'>Discount</td><td style='text-align:right;padding:4px;'>-R $discount</td></tr>";
        }
        $vatRow = '';
        if ($isVat) {
            $vat = number_format((float)($doc['tax_amount'] ?? 0), 2);
            $vatRow = "<tr><td colspan='3' style='text-align:right;padding:4px;'>VAT</td><td style='text-align:right;padding:4px;'>R $vat</td></tr>";
        }

        $deviceSection = '';
        if ($isJobDoc) {
            $device = trim(($doc['device_brand'] ?? '') . ' ' . ($doc['device_model'] ?? ''));
            $serial = htmlspecialchars($doc['device_serial_number'] ?? '');
            if ($device || $serial) {
                $deviceSection = "<p><strong>Device:</strong> " . htmlspecialchars($device) . ($serial ? " (Serial: $serial)" : '') . "</p>";
            }
        }

        $metaLine = $docType === 'invoice'
            ? "<strong>Invoice Date:</strong> " . htmlspecialchars($doc['invoice_date']) . "<br><strong>Due Date:</strong> " . htmlspecialchars($doc['due_date'] ?? '-')
            : "<strong>Valid for:</strong> " . htmlspecialchars((string)($doc['validity_days'] ?? 30)) . " days";

        $totalLabel = $docType === 'invoice' ? 'Total Due' : 'Total';
        $footerNote = $docType === 'invoice'
            ? 'Thank you for your business.'
            : 'Reply to this email to approve or discuss this quote.';

        $logoUrl = DocumentTheme::logoUrl($docType);
        $color = $theme['hex'];
        $disclaimer = htmlspecialchars(self::disclaimerText($docType));
        $dataLossBox = self::dataLossDisclaimerHtml();
        $bank = self::BANK;

        return <<<HTML
<div style="font-family:Arial,sans-serif;color:#222;max-width:600px;margin:0 auto;">
    <div style="border-bottom:4px solid {$color};padding-bottom:12px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;">
        <img src="{$logoUrl}" alt="Burn Computers" style="max-height:60px;">
    </div>
    <h2 style="color:{$color};margin-top:0;">{$docLabel} {$number}</h2>
    <p>Hi {$customerName},</p>
    <p>{$metaLine}</p>
    {$deviceSection}
    <table style="width:100%;border-collapse:collapse;margin-top:16px;">
        <thead>
            <tr style="background:#f3f4f6;">
                <th style="text-align:left;padding:6px;">Description</th>
                <th style="text-align:right;padding:6px;">Qty</th>
                <th style="text-align:right;padding:6px;">Rate</th>
                <th style="text-align:right;padding:6px;">Amount</th>
            </tr>
        </thead>
        <tbody>
            {$rows}
            {$discountRow}
            {$vatRow}
            <tr style="font-weight:bold;border-top:2px solid {$color};">
                <td colspan="3" style="text-align:right;padding:8px;">{$totalLabel}</td>
                <td style="text-align:right;padding:8px;">R {$total}</td>
            </tr>
        </tbody>
    </table>
    <p style="margin-top:24px;color:#666;font-size:13px;">{$footerNote}<br>Burn Computers</p>
    {$dataLossBox}
    <div style="margin-top:24px;padding-top:16px;border-top:1px solid #ddd;display:flex;gap:24px;font-size:11px;color:#777;">
        <div style="flex:1;">
            <strong>Disclaimer</strong><br>{$disclaimer}
        </div>
        <div style="flex:1;">
            <strong>Banking Details</strong><br>
            Bank: {$bank['bank_name']}<br>
            Account Holder: {$bank['account_holder']}<br>
            Account Number: {$bank['account_number']}<br>
            Branch Code: {$bank['branch_code']}<br>
            All prices are in South African Rand. Please use the document number as payment reference.
        </div>
    </div>
</div>
HTML;
    }

    // V3-imported line items came through with inconsistent key casing depending on which
    // era/export they came from -- lowercase ('desc','qty','rate','amount') is the vast
    // majority, but a handful of the most recent invoices use PascalCase
    // ('Desc','Qty','Rate','Amount','Discount','Tax'). Normalize once here instead of
    // repeating a growing ??-chain at every render call site.
    private static function normalizeLineItem($item) {
        $item = (array)$item;
        return [
            'description' => $item['description'] ?? $item['desc'] ?? $item['Desc'] ?? '',
            'qty' => $item['qty'] ?? $item['quantity'] ?? $item['Qty'] ?? 1,
            'rate' => $item['rate'] ?? $item['Rate'] ?? 0,
            'amount' => $item['amount'] ?? $item['Amount'] ?? null,
        ];
    }

    private static function htmlRows($lineItems) {
        $rows = '';
        foreach ((array)$lineItems as $rawItem) {
            $item = self::normalizeLineItem($rawItem);
            $desc = htmlspecialchars($item['description']);
            $qty = htmlspecialchars((string)$item['qty']);
            $rate = number_format((float)$item['rate'], 2);
            $amount = number_format((float)($item['amount'] ?? ($item['qty'] * $item['rate'])), 2);
            $rows .= "<tr><td style='padding:6px;border-bottom:1px solid #eee;white-space:pre-wrap;'>$desc</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;text-align:right;'>$qty</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;text-align:right;'>R $rate</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;text-align:right;'>R $amount</td></tr>";
        }
        return $rows;
    }

    public static function text($doc, $lineItems, $docType) {
        if ($docType === 'quote' && $doc['total_amount'] === null) {
            return self::multiOptionQuoteText($doc, $lineItems);
        }
        $theme = DocumentTheme::get($docType);
        $isVat = !empty($doc['vat_enabled']);
        $docLabel = ($isVat ? '' : 'Non-VAT ') . $theme['label'];
        $number = $docType === 'invoice' ? $doc['invoice_number'] : $doc['quote_number'];

        $lines = ["$docLabel $number", ''];
        foreach ((array)$lineItems as $rawItem) {
            $item = self::normalizeLineItem($rawItem);
            $amount = number_format((float)($item['amount'] ?? ($item['qty'] * $item['rate'])), 2);
            $lines[] = "- {$item['description']}: R $amount";
        }
        $lines[] = '';
        $totalLabel = $docType === 'invoice' ? 'Total Due' : 'Total';
        $lines[] = "$totalLabel: R " . number_format((float)$doc['total_amount'], 2);
        $lines[] = $docType === 'invoice'
            ? 'Due Date: ' . ($doc['due_date'] ?? '-')
            : 'Valid for ' . ($doc['validity_days'] ?? 30) . ' days';
        $lines[] = '';
        $lines[] = $docType === 'invoice' ? 'Thank you for your business.' : 'Reply to this email to approve or discuss this quote.';
        $lines[] = 'Burn Computers';
        $lines[] = '';
        $lines = array_merge($lines, self::dataLossDisclaimerTextLines());
        $lines[] = 'Disclaimer: ' . self::disclaimerText($docType);
        $lines[] = '';
        $bank = self::BANK;
        $lines[] = 'Banking Details:';
        $lines[] = "Bank: {$bank['bank_name']}";
        $lines[] = "Account Holder: {$bank['account_holder']}";
        $lines[] = "Account Number: {$bank['account_number']}";
        $lines[] = "Branch Code: {$bank['branch_code']}";
        $lines[] = 'All prices are in South African Rand. Please use the document number as payment reference.';
        return implode("\n", $lines);
    }

    public static function pdf($doc, $lineItems, $docType) {
        if ($docType === 'quote' && $doc['total_amount'] === null) {
            return self::multiOptionQuotePdf($doc, $lineItems);
        }
        $isVat = !empty($doc['vat_enabled']);
        $isJobDoc = !empty($doc['job_id']);
        $docLabel = ($isVat ? '' : 'NON-VAT ') . strtoupper(DocumentTheme::get($docType)['label']);
        $number = $docType === 'invoice' ? $doc['invoice_number'] : $doc['quote_number'];

        $pdf = new SimplePdf();
        [$r, $g, $b] = self::renderHeaderPdf($pdf, $docType, "$docLabel #$number");

        if ($docType === 'invoice') {
            $columns = [
                ['label' => 'Invoice Date', 'value' => $doc['invoice_date'] ?? ''],
                ['label' => 'Due Date', 'value' => $doc['due_date'] ?? '-'],
                ['label' => 'Payment Status', 'value' => self::invoiceStatusLabel($doc['status'] ?? ''), 'color' => self::statusColorPdf($doc['status'] ?? '')],
            ];
        } else {
            $validUntil = date('Y-m-d', strtotime(($doc['created_at'] ?? 'now') . ' + ' . ($doc['validity_days'] ?? 30) . ' days'));
            $columns = [
                ['label' => 'Date', 'value' => substr((string)($doc['created_at'] ?? ''), 0, 10)],
                ['label' => 'Valid Until', 'value' => $validUntil],
                ['label' => 'Status', 'value' => ucfirst(str_replace('_', ' ', $doc['status'] ?? '')), 'color' => self::statusColorPdf($doc['status'] ?? '')],
            ];
        }
        $y = self::renderCustomerBlockPdf($pdf, 100, $doc);
        $y = self::renderInfoPanelPdf($pdf, $y, $columns);

        // Independent optional subject line -- own column on quotes/invoices (not the
        // job's Fault Reported text, which already has its own row further down in Device
        // & Job Details for job-linked documents -- this used to double up on that same
        // complaint text under a "Subject" label, which read as a duplicate rather than an
        // actual subject). Omitted entirely when blank, same rule the user gave for jobs.
        $subject = trim((string)($doc['subject'] ?? ''));
        if ($subject !== '') {
            $y = self::renderSectionLabelPdf($pdf, $y, 'Subject');
            $pdf->text(40, $y, $subject, 11, true);
            $y += 22;
        }

        // Negligence warning banner
        if ($isJobDoc && ($doc['job_negligence'] ?? '') === 'customer') {
            $y = self::renderNegligenceBoxPdf($pdf, $y);
        }

        if ($isJobDoc) {
            $device = trim(($doc['device_brand'] ?? '') . ' ' . ($doc['device_model'] ?? ''));
            // Some legacy V3-imported devices have junk placeholder brand/model like "* *"
            // instead of real data or a blank -- treat that as no device info rather than
            // surfacing the placeholder as if it were a real value.
            if (trim(str_replace(['*', ' '], '', $device)) === '') $device = '';
            $device .= ($device !== '' && !empty($doc['device_serial_number'])) ? ' (S/N: ' . $doc['device_serial_number'] . ')' : '';
            $complaint = trim((string)($doc['job_customer_complaint'] ?? ''));
            $result = $doc['job_result'] ?? '';
            $workDone = $result === 'fix' ? 'Fixed' : ($result === 'no-fix' ? 'Not Fixed' : '');
            $hasDetails = trim($device) !== '' || $complaint !== '' || $workDone !== '';
            if ($hasDetails) {
                $y = self::renderSectionLabelPdf($pdf, $y, 'Device & Job Details');
                if (trim($device) !== '') $y = self::renderDetailRowPdf($pdf, $y, 'Device', $device);
                if ($complaint !== '') $y = self::renderDetailRowPdf($pdf, $y, 'Fault Reported', $complaint);
                if ($workDone !== '') $y = self::renderDetailRowPdf($pdf, $y, 'Work Done', $workDone);
                $y += 6;
            }
        }

        $y = self::renderSectionLabelPdf($pdf, $y, 'Line Items');

        // Table header -- also redrawn at the top of any continuation page so a long line-item
        // list (e.g. a bulk invoice with 50+ items) stays readable after a page break.
        $drawTableHeader = function () use ($pdf, $r, $g, $b, &$y) {
            $pdf->setFillColor($r, $g, $b);
            $pdf->rect(40, $y, 515, 20);
            $pdf->setTextColor(255, 255, 255);
            $pdf->text(46, $y + 14, '#', 9, true);
            $pdf->text(64, $y + 14, 'Description', 9, true);
            $pdf->text(340, $y + 14, 'Qty', 9, true);
            $pdf->text(400, $y + 14, 'Rate', 9, true);
            $pdf->text(480, $y + 14, 'Amount', 9, true);
            $y += 34;
            $pdf->setTextColor(0, 0, 0);
        };
        $drawTableHeader();

        // Bottom margin for line-item rows -- leaves enough room below for the totals block
        // (checked separately after the loop) before the footer block further down the page.
        $itemsBottomMargin = 770;
        $subtotal = 0.0;
        $idx = 0;
        foreach ((array)$lineItems as $rawItem) {
            $idx++;
            $item = self::normalizeLineItem($rawItem);
            $desc = (string)$item['description'];
            $qty = (string)$item['qty'];
            $rate = number_format((float)$item['rate'], 2);
            $amountFloat = (float)($item['amount'] ?? ($item['qty'] * $item['rate']));
            $amount = number_format($amountFloat, 2);
            $subtotal += $amountFloat;
            // Preserve explicit line breaks (typed by staff in autogrowing textareas) and spaces (e.g. "1 234 456")
            $rawLines = preg_split('/\r\n|\r|\n/', (string)$desc);
            $descLines = [];
            foreach ($rawLines as $rawLine) {
                $rawLine = str_replace(["\xC2\xA0", "\u{00A0}", '&nbsp;'], ' ', $rawLine);
                if (trim($rawLine) === '') {
                    $descLines[] = '';
                    continue;
                }
                $wrapped = explode("\n", wordwrap($rawLine, 40, "\n", false));
                foreach ($wrapped as $w) {
                    $descLines[] = $w;
                }
            }
            if (empty($descLines)) $descLines = [''];
            $rowHeight = count($descLines) * 12 + 4;
            if ($y + $rowHeight > $itemsBottomMargin) {
                $pdf->newPage();
                $y = 50;
                $drawTableHeader();
            }
            $pdf->text(46, $y, (string)$idx, 9);
            $pdf->text(340, $y, $qty, 9);
            $pdf->text(400, $y, "R $rate", 9);
            $pdf->text(480, $y, "R $amount", 9);
            foreach ($descLines as $line) {
                $pdf->text(64, $y, $line, 9);
                $y += 12;
            }
            $y += 4;
        }

        // Totals block (subtotal/discount/VAT/total) must land above the footer block -- if a
        // long item list leaves too little room on this page, start a fresh page for it.
        if ($y + 90 > 680) {
            $pdf->newPage();
            $y = 50;
        }

        $y += 10;
        $pdf->line(40, $y, 555, $y);
        $y += 16;

        $pdf->text(400, $y, 'Sub Total:', 9, true);
        $pdf->text(480, $y, 'R ' . number_format($subtotal, 2), 9);
        $y += 16;

        if ((float)($doc['discount_amount'] ?? 0) > 0) {
            $pdf->text(400, $y, 'Discount:', 9, true);
            $pdf->text(480, $y, '-R ' . number_format((float)$doc['discount_amount'], 2), 9);
            $y += 16;
        }
        if ($isVat) {
            $pdf->text(400, $y, 'VAT:', 9, true);
            $pdf->text(480, $y, 'R ' . number_format((float)($doc['tax_amount'] ?? 0), 2), 9);
            $y += 16;
        }

        $totalLabel = $docType === 'invoice' ? 'Balance Due:' : 'Total:';
        $pdf->setTextColor($r, $g, $b);
        $pdf->text(400, $y, $totalLabel, 12, true);
        $pdf->text(480, $y, 'R ' . number_format((float)$doc['total_amount'], 2), 12, true);
        $pdf->setTextColor(0, 0, 0);
        $y += 20;

        // Customer-facing notes -- invoices.notes / quotes.description (the "Quote Notes"
        // field in EditQuotePage). Never rendered before 2026-08-12 despite being editable
        // right up until send -- staff typed notes here expecting the customer to see them
        // on the PDF and they silently never did.
        $notesText = trim((string)($docType === 'invoice' ? ($doc['notes'] ?? '') : ($doc['description'] ?? '')));
        if ($notesText !== '') {
            if ($y + 40 > 680) { $pdf->newPage(); $y = 50; }
            $y = self::renderSectionLabelPdf($pdf, $y, 'Notes');
            foreach (explode("\n", wordwrap($notesText, 95, "\n", true)) as $line) {
                $pdf->text(40, $y, $line, 9);
                $y += 12;
            }
            $y += 10;
        }

        // Footer block -- Bank & Payment Details, the highlighted Data & Liability box, then
        // plain Terms & Conditions -- anchored near the bottom of the page for a consistent
        // look on short documents, or pushed to a fresh page when content runs long.
        $y = self::footerAnchorPdf($pdf, $y);
        $y = self::renderBankBoxPdf($pdf, $y);
        $y = self::renderDataLossBoxPdf($pdf, $y);
        $y += 10;
        self::renderTermsPdf($pdf, $y, $docType);

        return $pdf->output();
    }

    // Shared filename convention for every generated PDF: Company_StockCode_Number.pdf
    // (stock code segment omitted when the document has none, e.g. a general quote/invoice
    // with no linked job). Each part is sanitized to underscore-joined alphanumerics so the
    // result is safe as a filename on every OS/email client.
    private static function sanitizeFilenamePart($value) {
        return trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string)$value), '_');
    }

    public static function buildPdfFilename($company, $stockCode, $number) {
        $parts = [];
        $company = self::sanitizeFilenamePart($company);
        $parts[] = $company !== '' ? $company : 'Customer';
        $stockCode = self::sanitizeFilenamePart($stockCode);
        if ($stockCode !== '') $parts[] = $stockCode;
        $number = self::sanitizeFilenamePart($number);
        if ($number !== '') $parts[] = $number;
        return implode('_', $parts) . '.pdf';
    }

    public static function pdfFilename($doc, $docType) {
        $number = $docType === 'invoice' ? $doc['invoice_number'] : $doc['quote_number'];
        return self::buildPdfFilename($doc['customer_name'] ?? '', $doc['stock_code'] ?? '', $number);
    }

    // Delivery notes: one line per job, no pricing — just a record of what left the
    // workshop, grouped strictly by customer (never mixed), with a "Received By" line.
    public static function deliveryNoteHtml($note) {
        $theme = DocumentTheme::get('delivery_note');
        $logoUrl = DocumentTheme::logoUrl('delivery_note');
        $color = $theme['hex'];
        $number = htmlspecialchars($note['delivery_note_number']);
        $customerName = htmlspecialchars($note['customer_name'] ?? '');
        $date = htmlspecialchars($note['delivery_date']);
        $disclaimer = htmlspecialchars(self::disclaimerText('delivery'));
        $dataLossBox = self::dataLossDisclaimerHtml();

        $rows = '';
        foreach ((array)$note['jobs'] as $job) {
            $jobNumber = htmlspecialchars($job['job_number'] ?? '');
            $device = htmlspecialchars(trim(($job['device_brand'] ?? '') . ' ' . ($job['device_model'] ?? '')));
            $serial = htmlspecialchars($job['device_serial_number'] ?? '');
            $desc = htmlspecialchars($job['description'] ?? '');
            $rows .= "<tr>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;'>$jobNumber</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;'>$device" . ($serial ? " (S/N: $serial)" : '') . "</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;'>$desc</td>"
                . "</tr>";
        }

        $notesBlock = !empty($note['notes'])
            ? "<p><strong>Notes:</strong> " . htmlspecialchars($note['notes']) . "</p>"
            : '';
        $receivedBlock = !empty($note['received_by'])
            ? "<p><strong>Received By:</strong> " . htmlspecialchars($note['received_by']) . " on " . htmlspecialchars($note['received_at'] ?? $note['delivery_date']) . "</p>"
            : "<div style='margin-top:32px;'><div style='border-top:1px solid #333;width:250px;margin-top:32px;'></div><p style='font-size:12px;color:#666;'>Received By (Signature / Name) &amp; Date</p></div>";

        return <<<HTML
<div style="font-family:Arial,sans-serif;color:#222;max-width:600px;margin:0 auto;">
    <div style="border-bottom:4px solid {$color};padding-bottom:12px;margin-bottom:16px;">
        <img src="{$logoUrl}" alt="Burn Computers" style="max-height:60px;">
    </div>
    <h2 style="color:{$color};margin-top:0;">Delivery Note {$number}</h2>
    <p>Hi {$customerName},</p>
    <p><strong>Delivery Date:</strong> {$date}</p>
    <table style="width:100%;border-collapse:collapse;margin-top:16px;">
        <thead>
            <tr style="background:#f3f4f6;">
                <th style="text-align:left;padding:6px;">Job #</th>
                <th style="text-align:left;padding:6px;">Device</th>
                <th style="text-align:left;padding:6px;">Description</th>
            </tr>
        </thead>
        <tbody>
            {$rows}
        </tbody>
    </table>
    {$notesBlock}
    {$receivedBlock}
    {$dataLossBox}
    <div style="margin-top:24px;padding-top:16px;border-top:1px solid #ddd;font-size:11px;color:#777;">
        <strong>Disclaimer</strong><br>{$disclaimer}
    </div>
</div>
HTML;
    }

    public static function deliveryNoteText($note) {
        $lines = ["Delivery Note {$note['delivery_note_number']}", ''];
        $lines[] = 'Delivery Date: ' . $note['delivery_date'];
        $lines[] = '';
        foreach ((array)$note['jobs'] as $job) {
            $device = trim(($job['device_brand'] ?? '') . ' ' . ($job['device_model'] ?? ''));
            $lines[] = "- Job {$job['job_number']}: $device" . (!empty($job['description']) ? ' — ' . $job['description'] : '');
        }
        $lines[] = '';
        if (!empty($note['notes'])) {
            $lines[] = 'Notes: ' . $note['notes'];
            $lines[] = '';
        }
        $lines[] = !empty($note['received_by'])
            ? 'Received By: ' . $note['received_by'] . ' on ' . ($note['received_at'] ?? $note['delivery_date'])
            : 'Received By: ___________________________';
        $lines[] = '';
        $lines = array_merge($lines, self::dataLossDisclaimerTextLines());
        $lines[] = 'Disclaimer: ' . self::disclaimerText('delivery');
        return implode("\n", $lines);
    }

    public static function deliveryNotePdf($note) {
        [$r, $g, $b] = self::renderHeaderPdf($pdf = new SimplePdf(), 'delivery_note', "DELIVERY NOTE #{$note['delivery_note_number']}");

        $y = self::renderCustomerBlockPdf($pdf, 100, $note);
        $y = self::renderInfoPanelPdf($pdf, $y, [
            ['label' => 'Delivery Date', 'value' => $note['delivery_date'] ?? ''],
            ['label' => 'Jobs', 'value' => (string)count((array)$note['jobs'])],
        ]);
        $y = self::renderSectionLabelPdf($pdf, $y, 'Items');

        $pdf->setFillColor($r, $g, $b);
        $pdf->rect(40, $y, 515, 20);
        $pdf->setTextColor(255, 255, 255);
        $pdf->text(46, $y + 14, 'Job #', 9, true);
        $pdf->text(150, $y + 14, 'Device', 9, true);
        $pdf->text(340, $y + 14, 'Description', 9, true);
        $y += 28;

        $pdf->setTextColor(0, 0, 0);
        foreach ((array)$note['jobs'] as $job) {
            $device = trim(($job['device_brand'] ?? '') . ' ' . ($job['device_model'] ?? ''));
            $pdf->text(46, $y, (string)($job['job_number'] ?? ''), 9);
            $pdf->text(150, $y, substr($device, 0, 30), 9);
            $pdf->text(340, $y, substr((string)($job['description'] ?? ''), 0, 30), 9);
            $y += 16;
        }

        $y += 20;
        if (!empty($note['notes'])) {
            $pdf->text(40, $y, 'Notes: ' . $note['notes'], 9);
            $y += 20;
        }

        if (!empty($note['received_by'])) {
            $pdf->text(40, $y, 'Received By: ' . $note['received_by'] . ' on ' . ($note['received_at'] ?? $note['delivery_date']), 10, true);
        } else {
            $y += 20;
            $pdf->line(40, $y, 290, $y);
            $pdf->text(40, $y + 12, 'Received By (Signature / Name) & Date', 8);
        }

        $footerY = max(760, self::renderDataLossBoxPdf($pdf));
        self::renderTermsPdf($pdf, $footerY + 10, 'delivery');

        return $pdf->output();
    }

    public static function deliveryNotePdfFilename($note) {
        // No single stock code -- a delivery note can cover several jobs at once.
        return self::buildPdfFilename($note['customer_name'] ?? '', '', $note['delivery_note_number']);
    }

    // Customer statement: a running list of a customer's issued invoices (void/draft excluded
    // -- those aren't real charges) with a paid/outstanding summary. Simple by design: one flat
    // list + totals, not a full debit/credit ledger (no per-transaction payment log exists yet
    // to build one from).
    public static function statementHtml($customer, $invoices, $totals, $asOf) {
        $theme = DocumentTheme::get('statement');
        $logoUrl = DocumentTheme::logoUrl('statement');
        $color = $theme['hex'];
        $customerName = htmlspecialchars($customer['name'] ?? '');
        $disclaimer = htmlspecialchars(self::disclaimerText('statement'));
        $dataLossBox = self::dataLossDisclaimerHtml();
        $bank = self::BANK;

        $rows = '';
        foreach ($invoices as $inv) {
            $jobStock = [];
            // Owner statements combine every branch's invoices (see CustomerStatementController)
            // -- tag each branch-sourced row so it's clear which branch it belongs to, since the
            // owner itself never sees this on their own invoices.
            if (!empty($inv['branch_name'])) $jobStock[] = 'Branch: ' . $inv['branch_name'];
            if (!empty($inv['job_number'])) $jobStock[] = 'Job ' . $inv['job_number'];
            if (!empty($inv['stock_code'])) $jobStock[] = 'Stock ' . $inv['stock_code'];
            $jobStockLine = $jobStock ? "<div style='font-size:11px;color:#888;margin-top:2px'>" . htmlspecialchars(implode(' &middot; ', $jobStock)) . "</div>" : '';

            $rows .= "<tr>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;'>" . htmlspecialchars($inv['invoice_date']) . "</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;'>" . htmlspecialchars($inv['invoice_number']) . "</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;'>" . htmlspecialchars($inv['description'] ?? '') . "{$jobStockLine}</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;text-align:right;'>R " . number_format((float)$inv['total_amount'], 2) . "</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;text-align:right;'>R " . number_format((float)$inv['amount_paid'], 2) . "</td>"
                . "<td style='padding:6px;border-bottom:1px solid #eee;text-align:right;font-weight:" . ((float)$inv['amount_remaining'] > 0 ? 'bold' : 'normal') . ";'>R " . number_format((float)$inv['amount_remaining'], 2) . "</td>"
                . "</tr>";
        }

        return <<<HTML
<div style="font-family:Arial,sans-serif;color:#222;max-width:700px;margin:0 auto;">
    <div style="border-bottom:4px solid {$color};padding-bottom:12px;margin-bottom:16px;">
        <img src="{$logoUrl}" alt="Burn Computers" style="max-height:60px;">
    </div>
    <h2 style="color:{$color};margin-top:0;">Statement of Account</h2>
    <p>Hi {$customerName},<br>As of {$asOf}.</p>
    <table style="width:100%;border-collapse:collapse;margin-top:16px;">
        <thead>
            <tr style="background:#f3f4f6;">
                <th style="text-align:left;padding:6px;">Date</th>
                <th style="text-align:left;padding:6px;">Invoice #</th>
                <th style="text-align:left;padding:6px;">Description</th>
                <th style="text-align:right;padding:6px;">Total</th>
                <th style="text-align:right;padding:6px;">Paid</th>
                <th style="text-align:right;padding:6px;">Balance</th>
            </tr>
        </thead>
        <tbody>
            {$rows}
            <tr style="font-weight:bold;border-top:2px solid {$color};">
                <td colspan="3" style="text-align:right;padding:8px;">Totals</td>
                <td style="text-align:right;padding:8px;">R {$totals['invoiced']}</td>
                <td style="text-align:right;padding:8px;">R {$totals['paid']}</td>
                <td style="text-align:right;padding:8px;">R {$totals['outstanding']}</td>
            </tr>
        </tbody>
    </table>
    <p style="margin-top:24px;color:#666;font-size:13px;">Thank you for your business.<br>Burn Computers</p>
    {$dataLossBox}
    <div style="margin-top:24px;padding-top:16px;border-top:1px solid #ddd;display:flex;gap:24px;font-size:11px;color:#777;">
        <div style="flex:1;">
            <strong>Disclaimer</strong><br>{$disclaimer}
        </div>
        <div style="flex:1;">
            <strong>Banking Details</strong><br>
            Bank: {$bank['bank_name']}<br>
            Account Holder: {$bank['account_holder']}<br>
            Account Number: {$bank['account_number']}<br>
            Branch Code: {$bank['branch_code']}<br>
            All prices are in South African Rand. Please use the customer account number or invoice number as payment reference.
        </div>
    </div>
</div>
HTML;
    }

    public static function statementText($customer, $invoices, $totals, $asOf) {
        $lines = ["Statement of Account — " . ($customer['name'] ?? ''), "As of $asOf", ''];
        foreach ($invoices as $inv) {
            $jobStock = [];
            if (!empty($inv['branch_name'])) $jobStock[] = 'Branch: ' . $inv['branch_name'];
            if (!empty($inv['job_number'])) $jobStock[] = 'Job ' . $inv['job_number'];
            if (!empty($inv['stock_code'])) $jobStock[] = 'Stock ' . $inv['stock_code'];
            $jobStockText = $jobStock ? ' [' . implode(', ', $jobStock) . ']' : '';
            $lines[] = "- {$inv['invoice_date']} {$inv['invoice_number']}{$jobStockText}: Total R " . number_format((float)$inv['total_amount'], 2)
                . ", Paid R " . number_format((float)$inv['amount_paid'], 2)
                . ", Balance R " . number_format((float)$inv['amount_remaining'], 2);
        }
        $lines[] = '';
        $lines[] = "Total Invoiced: R {$totals['invoiced']}";
        $lines[] = "Total Paid: R {$totals['paid']}";
        $lines[] = "Total Outstanding: R {$totals['outstanding']}";
        $lines[] = '';
        $lines[] = 'Thank you for your business.';
        $lines[] = 'Burn Computers';
        $lines[] = '';
        $lines = array_merge($lines, self::dataLossDisclaimerTextLines());
        $lines[] = 'Disclaimer: ' . self::disclaimerText('statement');
        $lines[] = '';
        $bank = self::BANK;
        $lines[] = 'Banking Details:';
        $lines[] = "Bank: {$bank['bank_name']}";
        $lines[] = "Account Holder: {$bank['account_holder']}";
        $lines[] = "Account Number: {$bank['account_number']}";
        $lines[] = "Branch Code: {$bank['branch_code']}";
        return implode("\n", $lines);
    }

    public static function statementPdf($customer, $invoices, $totals, $asOf) {
        [$r, $g, $b] = self::renderHeaderPdf($pdf = new SimplePdf(), 'statement', 'STATEMENT OF ACCOUNT');

        $y = self::renderCustomerBlockPdf($pdf, 100, $customer);
        $y = self::renderInfoPanelPdf($pdf, $y, [
            ['label' => 'As Of', 'value' => $asOf],
            ['label' => 'Outstanding', 'value' => 'R ' . $totals['outstanding'], 'color' => (float)str_replace(',', '', $totals['outstanding']) > 0 ? [220, 38, 38] : [22, 163, 74]],
        ]);
        $y = self::renderSectionLabelPdf($pdf, $y, 'Invoices');

        // Full invoice list always prints, however long -- pages beyond the first repeat this
        // same header row so a statement is never silently truncated (was previously capped at
        // whatever fit on one page, with a "see the portal for the full list" note instead).
        $drawTableHeader = function () use ($pdf, $r, $g, $b, &$y) {
            $pdf->setFillColor($r, $g, $b);
            $pdf->rect(40, $y, 515, 20);
            $pdf->setTextColor(255, 255, 255);
            $pdf->text(46, $y + 14, 'Date', 9, true);
            $pdf->text(110, $y + 14, 'Invoice #', 9, true);
            $pdf->text(210, $y + 14, 'Description', 9, true);
            $pdf->text(390, $y + 14, 'Total', 9, true);
            $pdf->text(450, $y + 14, 'Paid', 9, true);
            $pdf->text(505, $y + 14, 'Balance', 9, true);
            $y += 28;
            $pdf->setTextColor(0, 0, 0);
        };
        $drawTableHeader();

        $bottomMargin = 750;
        foreach ($invoices as $inv) {
            $jobStock = [];
            if (!empty($inv['branch_name'])) $jobStock[] = 'Branch: ' . $inv['branch_name'];
            if (!empty($inv['job_number'])) $jobStock[] = 'Job ' . $inv['job_number'];
            if (!empty($inv['stock_code'])) $jobStock[] = 'Stock ' . $inv['stock_code'];
            $rowHeight = 15 + ($jobStock ? 12 : 0);

            if ($y + $rowHeight > $bottomMargin) {
                $pdf->newPage();
                $y = 50;
                $drawTableHeader();
            }

            $pdf->text(46, $y, (string)$inv['invoice_date'], 8);
            $pdf->text(110, $y, (string)$inv['invoice_number'], 8);
            $pdf->text(210, $y, substr((string)($inv['description'] ?? ''), 0, 28), 8);
            $pdf->text(390, $y, 'R ' . number_format((float)$inv['total_amount'], 2), 8);
            $pdf->text(450, $y, 'R ' . number_format((float)$inv['amount_paid'], 2), 8);
            $pdf->text(505, $y, 'R ' . number_format((float)$inv['amount_remaining'], 2), 8);
            $y += 15;

            if ($jobStock) {
                $pdf->setTextColor(140, 140, 140);
                $pdf->text(210, $y, implode('   |   ', $jobStock), 7);
                $pdf->setTextColor(0, 0, 0);
                $y += 12;
            }
        }

        // Totals block needs ~90pt -- if the last invoice row left too little room, start fresh
        // rather than let it collide with the footer.
        if ($y + 90 > 780) {
            $pdf->newPage();
            $y = 50;
        }
        $y += 8;
        $pdf->line(40, $y, 555, $y);
        $y += 16;
        $pdf->text(390, $y, 'Total Invoiced:', 9, true);
        $pdf->text(505, $y, 'R ' . $totals['invoiced'], 9);
        $y += 15;
        $pdf->text(390, $y, 'Total Paid:', 9, true);
        $pdf->text(505, $y, 'R ' . $totals['paid'], 9);
        $y += 15;
        $pdf->setTextColor($r, $g, $b);
        $pdf->text(390, $y, 'Total Outstanding:', 12, true);
        $pdf->text(505, $y, 'R ' . $totals['outstanding'], 12, true);
        $pdf->setTextColor(0, 0, 0);
        $y += 20;

        $y = self::footerAnchorPdf($pdf, $y);
        $y = self::renderBankBoxPdf($pdf, $y);
        $y = self::renderDataLossBoxPdf($pdf, $y);
        $y += 10;
        self::renderTermsPdf($pdf, $y, 'statement');

        return $pdf->output();
    }

    // Standalone intake disclaimer/consent form -- signed on paper by walk-in, posted, or
    // regular-client drop-offs, separate from (and never embedded in) the quote/invoice/job
    // card documents. $context is optional -- blank fields print fine for a walk-in signing
    // before any job record exists yet; pass customer/device/job info to prefill it instead.
    // $daysThreshold/$dailyRate are read from app_settings by the caller, not hardcoded here,
    // so the printed wording can never drift from what the billing side actually enforces.
    public static function disclaimerPdf($context = [], $daysThreshold = 90, $dailyRate = 15.0) {
        [$r, $g, $b] = self::renderHeaderPdf($pdf = new SimplePdf(), 'disclaimer', 'CUSTOMER DISCLAIMER & CONSENT');

        $y = self::renderCustomerBlockPdf($pdf, 100, $context);
        $y = self::renderInfoPanelPdf($pdf, $y, [
            ['label' => 'Device', 'value' => trim(($context['device_brand'] ?? '') . ' ' . ($context['device_model'] ?? ''))],
            ['label' => 'Job / Stock #', 'value' => $context['job_number'] ?? ($context['stock_code'] ?? '')],
            ['label' => 'Date', 'value' => date('Y-m-d')],
        ]);

        $rate = number_format($dailyRate, 2);
        $sections = [
            'Data & Liability' => self::DATA_LOSS_DISCLAIMER,
            'Diagnostic & Repair Authorisation' => 'A written estimate will be provided before any chargeable repair work begins, and no '
                . 'work beyond that estimate is carried out without further approval. If a quote is declined after diagnosis, a '
                . 'diagnostic fee may still apply for the assessment already carried out.',
            'Ownership, Payment & Storage' => "All goods remain the property of Burn Computers until paid in full, and Burn Computers "
                . "may retain any item until payment is received in full (a right of retention under South African law). If an item "
                . "is ready for collection and is not collected within $daysThreshold days of being marked ready, it will be marked "
                . "Unclaimed and a storage fee of R $rate per day will begin accruing on the account from that date, for as long as "
                . "the item remains uncollected. Burn Computers does not sell or otherwise dispose of an uncollected item without "
                . "first obtaining a court judgment for any amount owed, in accordance with South African law.",
            'Warranty' => 'New or reconditioned parts and labour are warranted for a minimum of three months from installation. '
                . 'This warranty is void where the fault results from misuse, liquid damage, power surge, physical damage, or '
                . 'ordinary wear and tear, and does not cover unrelated faults.',
            'Negligence & Damage Assessment' => 'Where a fault is found to result from customer negligence or misuse, this will be '
                . 'noted on the job record and standard warranty exclusions will apply to that item.',
        ];

        // Long disclaimer bodies (five sections plus the signature block below) can easily run
        // past the bottom of an A4 page -- SimplePdf has no auto-pagination, so without this
        // check the tail of the text silently renders off-page and gets cut off when printed.
        $bottomMargin = 780;
        foreach ($sections as $heading => $body) {
            $lines = explode("\n", wordwrap($body, 95, "\n", true));
            // Keep a heading from being stranded alone at the bottom with its body on the next page.
            if ($y + 20 + 12 > $bottomMargin) { $pdf->newPage(); $y = 50; }
            $y = self::renderSectionLabelPdf($pdf, $y, $heading);
            foreach ($lines as $line) {
                if ($y + 12 > $bottomMargin) { $pdf->newPage(); $y = 50; }
                $pdf->text(40, $y, $line, 9);
                $y += 12;
            }
            $y += 8;
        }

        // Signature block -- keep both signature lines together on the same page.
        if ($y + 90 > $bottomMargin) { $pdf->newPage(); $y = 50; }
        $y += 10;
        $pdf->line(40, $y, 280, $y);
        $pdf->line(320, $y, 555, $y);
        $y += 12;
        $pdf->setTextColor(120, 120, 120);
        $pdf->text(40, $y, 'CUSTOMER SIGNATURE', 8, true);
        $pdf->text(320, $y, 'PRINTED NAME', 8, true);
        $pdf->setTextColor(0, 0, 0);
        $y += 30;
        $pdf->line(40, $y, 280, $y);
        $pdf->line(320, $y, 555, $y);
        $y += 12;
        $pdf->setTextColor(120, 120, 120);
        $pdf->text(40, $y, 'DATE', 8, true);
        $pdf->text(320, $y, 'STAFF MEMBER', 8, true);
        $pdf->setTextColor(0, 0, 0);

        return $pdf->output();
    }

    public static function disclaimerPdfFilename($context = []) {
        return self::buildPdfFilename($context['customer_name'] ?? '', $context['stock_code'] ?? '', 'Disclaimer');
    }

    public static function statementPdfFilename($customer) {
        // Customer-level document, not tied to any single job/stock code.
        return self::buildPdfFilename($customer['name'] ?? '', '', 'Statement');
    }

    const CAUSE_LABELS = [
        'accidental_damage' => 'Accidental Damage',
        'manufacturing_defect' => 'Manufacturing Defect',
        'wear_and_tear' => 'Wear and Tear',
        'liquid_damage' => 'Liquid Damage',
        'power_surge' => 'Power Surge',
        'misuse' => 'Misuse',
        'undetermined' => 'Undetermined',
        'other' => 'Other',
    ];

    // Customer's registered/billing address, city and postal code combined into one display
    // line for insurance-facing documents -- returns '' when nothing is on file rather than
    // a line full of stray commas.
    private static function customerAddressLine($report) {
        $parts = array_filter([
            $report['customer_address'] ?? null,
            $report['customer_city'] ?? null,
            $report['customer_postal_code'] ?? null,
        ]);
        return implode(', ', $parts);
    }

    // Fault reports only: contact_name/contact_address/contact_phone/contact_email let a
    // report on a company account (e.g. a reseller) show a specific individual's details
    // instead -- any blank override field falls back to the account's own info. VAT/Reg stay
    // tied to the actual billed customer regardless (those describe the account, not a person).
    private static function faultReportContactRows($report) {
        $rows = [
            ['label' => 'Client', 'value' => $report['contact_name'] ?: ($report['customer_name'] ?? '')],
            ['label' => 'Address', 'value' => $report['contact_address'] ?: self::customerAddressLine($report)],
        ];
        $phone = $report['contact_phone'] ?: ($report['customer_phone'] ?? '');
        if (!empty($phone)) $rows[] = ['label' => 'Phone', 'value' => $phone];
        if (!empty($report['contact_email'])) $rows[] = ['label' => 'Email', 'value' => $report['contact_email']];
        if (!empty($report['customer_vat_number'])) $rows[] = ['label' => 'VAT', 'value' => $report['customer_vat_number']];
        if (!empty($report['customer_company_registration_number'])) $rows[] = ['label' => 'Reg', 'value' => $report['customer_company_registration_number']];
        return $rows;
    }

    // Fault reports: insurance-facing diagnostic assessment, always tied to a job/device.
    // Purple theme. No pricing table — narrative fields (fault, diagnosis, cause, recommendation).
    // Splits a free-text findings/notes field into short bullet points for the letter-style
    // layout (reference format lists findings as bullets, but our DB just stores one prose
    // field) -- naive sentence split on ". ", each re-punctuated and trimmed. Falls back to
    // the whole string as a single bullet if it doesn't look like multiple sentences.
    private static function toBullets($text) {
        $text = trim((string)$text);
        if ($text === '') return [];
        $sentences = preg_split('/(?<=[.!?])\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        return array_map('trim', $sentences);
    }

    private static function faultReportTitle($report) {
        $type = trim((string)($report['device_type'] ?? ''));
        return $type ? 'FAULT REPORT - ' . strtoupper($type) : 'FAULT REPORT';
    }

    public static function faultReportHtml($report) {
        // Matches the card-style PDF template (see faultReportPdf) using table-based layout --
        // safe across email clients that don't support flexbox/grid, unlike the PDF's absolute
        // positioning. Purple accents throughout, only white/plain body text on the letterhead
        // area shared with other doc types.
        $darkPurple = '#3a1d52';
        $midPurple = '#7b3fa0';
        $lightBg = '#f7f4fa';
        $logoUrl = DocumentTheme::logoUrl('fault_report');
        $customerName = htmlspecialchars($report['contact_name'] ?: ($report['customer_name'] ?? ''));
        $customerAddress = htmlspecialchars($report['contact_address'] ?: self::customerAddressLine($report));
        $customerPhone = $report['contact_phone'] ?: ($report['customer_phone'] ?? '');
        $customerPhoneLine = !empty($customerPhone) ? '<br>' . htmlspecialchars($customerPhone) : '';
        $customerEmailLine = !empty($report['contact_email']) ? '<br>' . htmlspecialchars($report['contact_email']) : '';
        $device = htmlspecialchars(trim(($report['device_brand'] ?? '') . ' ' . ($report['device_model'] ?? '')));
        $serial = htmlspecialchars($report['device_serial_number'] ?? 'N/A');
        $deviceType = htmlspecialchars($report['device_type'] ?? '');
        $code = htmlspecialchars($report['stock_code'] ?? $report['job_number'] ?? 'N/A');
        $jobCode = htmlspecialchars($report['job_number'] ?? 'N/A');
        $date = htmlspecialchars(date('d F Y', strtotime($report['report_date'])));
        $vatLine = !empty($report['customer_vat_number']) ? "<br><span style='color:#666;'>VAT:</span> " . htmlspecialchars($report['customer_vat_number']) : '';
        $regLine = !empty($report['customer_company_registration_number']) ? "<br><span style='color:#666;'>Reg:</span> " . htmlspecialchars($report['customer_company_registration_number']) : '';
        $dataLossBox = self::dataLossDisclaimerHtml();
        $disclaimer = htmlspecialchars(self::disclaimerText('fault_report'));

        $findings = self::toBullets($report['cause_notes'] ?? '');
        $findingsHtml = $findings ? "<h3 style='color:{$midPurple};margin:16px 0 4px;font-size:13px;border-bottom:1px solid #d9c9ea;padding-bottom:4px;'>Findings</h3><ul style='margin:0;padding-left:20px;'>"
            . implode('', array_map(fn($f) => '<li>' . htmlspecialchars($f) . '</li>', $findings)) . '</ul>' : '';

        $conclusionHtml = !empty($report['is_netr'])
            ? "<h3 style='color:{$midPurple};margin:16px 0 4px;font-size:13px;border-bottom:1px solid #d9c9ea;padding-bottom:4px;'>Conclusion</h3><p style='margin:0;'>The unit is not economically repairable.</p>"
            : '';

        $valueRow = '';
        if ($report['device_value'] || $report['estimated_repair_cost']) {
            $valueRow = "<table style='width:100%;border-collapse:collapse;margin-top:16px;background:{$lightBg};'><tr>"
                . "<td style='padding:10px 14px;'><span style='font-size:10px;text-transform:uppercase;color:#666;'>Device Value</span><br><span style='font-size:16px;font-weight:bold;color:{$darkPurple};'>R " . number_format((float)($report['device_value'] ?? 0), 2) . "</span></td>"
                . "<td style='padding:10px 14px;border-left:1px solid #e3d9ee;'><span style='font-size:10px;text-transform:uppercase;color:#666;'>Estimated Repair Cost</span><br><span style='font-size:16px;font-weight:bold;color:{$darkPurple};'>R " . number_format((float)($report['estimated_repair_cost'] ?? 0), 2) . "</span></td>"
                . "</tr></table>";
        }

        $verdictHtml = !empty($report['verdict'])
            ? "<div style='margin-top:12px;padding:10px 16px;background:{$darkPurple};color:#f3ecf9;border-radius:4px;font-weight:bold;text-align:center;'>" . htmlspecialchars($report['verdict']) . '</div>'
            : '';

        $faultDescHtml = !empty($report['fault_description']) ? "<h3 style='color:{$midPurple};margin:16px 0 4px;font-size:13px;border-bottom:1px solid #d9c9ea;padding-bottom:4px;'>Reported Condition</h3><p style='margin:0;'>" . nl2br(htmlspecialchars($report['fault_description'])) . '</p>' : '';
        $diagnosisHtml = !empty($report['diagnosis']) ? "<h3 style='color:{$midPurple};margin:16px 0 4px;font-size:13px;border-bottom:1px solid #d9c9ea;padding-bottom:4px;'>Diagnostics Performed</h3><p style='margin:0;'>" . nl2br(htmlspecialchars($report['diagnosis'])) . '</p>' : '';
        $recommendationHtml = !empty($report['recommendation'])
            ? "<h3 style='color:{$midPurple};margin:16px 0 4px;font-size:13px;border-bottom:1px solid #d9c9ea;padding-bottom:4px;'>Recommendation</h3><div style='background:{$lightBg};border-left:4px solid {$midPurple};padding:10px 16px;margin:0;'>" . nl2br(htmlspecialchars($report['recommendation'])) . '</div>'
            : '';

        $technician = htmlspecialchars($report['technician_name'] ?? '');
        $technicianRole = htmlspecialchars($report['technician_role'] ?: 'Technician | Burn Computers & Electronics');
        $phone = htmlspecialchars(self::CONTACT['phone']);
        $email = htmlspecialchars(self::CONTACT['email']);

        return <<<HTML
<div style="font-family:Arial,sans-serif;color:#222;max-width:650px;margin:0 auto;">
    <table style="width:100%;border-collapse:collapse;margin-bottom:10px;"><tr>
        <td style="vertical-align:top;">
            <img src="{$logoUrl}" alt="Burn Computers" style="max-width:150px;">
        </td>
        <td style="vertical-align:top;text-align:right;font-size:12px;color:#555;">
            <strong style="color:{$darkPurple};font-size:13px;">Burn Computers &amp; Electronics</strong><br>
            IT &amp; Microsoldering &mdash; Chip-Level Repairs<br>
            {$phone} &nbsp;|&nbsp; {$email}
        </td>
    </tr></table>
    <div style="height:4px;background:{$midPurple};margin-bottom:16px;"></div>

    <table style="width:100%;border-collapse:collapse;border-bottom:2px solid {$midPurple};padding-bottom:8px;margin-bottom:16px;"><tr>
        <td style="vertical-align:bottom;">
            <span style="font-size:19px;font-weight:bold;color:{$darkPurple};">Fault Report</span><br>
            <span style="font-size:10px;font-weight:bold;letter-spacing:0.5px;color:{$midPurple};text-transform:uppercase;">Diagnostic &amp; Assessment Summary</span>
        </td>
        <td style="vertical-align:bottom;text-align:right;font-size:11px;color:#666;">
            Reference Code<br><span style="font-size:14px;font-weight:bold;color:{$darkPurple};">{$code}</span><br>Date: {$date}
        </td>
    </tr></table>

    <table style="width:100%;border-collapse:separate;border-spacing:8px 0;margin-bottom:16px;"><tr>
        <td style="width:50%;vertical-align:top;background:{$lightBg};border:1px solid #e3d9ee;border-radius:4px;padding:10px 14px;">
            <span style="font-size:10px;font-weight:bold;letter-spacing:0.5px;color:{$midPurple};text-transform:uppercase;">Client Details</span><br>
            <strong>{$customerName}</strong>{$vatLine}{$regLine}<br>
            {$customerAddress}{$customerPhoneLine}{$customerEmailLine}
        </td>
        <td style="width:50%;vertical-align:top;background:{$lightBg};border:1px solid #e3d9ee;border-radius:4px;padding:10px 14px;">
            <span style="font-size:10px;font-weight:bold;letter-spacing:0.5px;color:{$midPurple};text-transform:uppercase;">Device Details</span><br>
            Type: <strong>{$deviceType}</strong><br>
            Model: <strong>{$device}</strong><br>
            Serial: <strong>{$serial}</strong><br>
            Job Code: <strong>{$jobCode}</strong>
        </td>
    </tr></table>

    {$faultDescHtml}
    {$diagnosisHtml}
    {$findingsHtml}
    {$conclusionHtml}
    {$recommendationHtml}
    {$valueRow}
    {$verdictHtml}

    <table style="width:100%;border-collapse:collapse;margin-top:20px;"><tr>
        <td style="vertical-align:top;">
            <strong style="color:{$darkPurple};font-size:13px;">{$technician}</strong><br>
            <span style="font-size:11px;color:#666;">{$technicianRole}</span>
        </td>
        <td style="vertical-align:top;text-align:right;font-size:11px;color:#555;">
            {$phone}<br>{$email}
        </td>
    </tr></table>

    {$dataLossBox}
    <div style="margin-top:24px;padding-top:16px;border-top:1px solid #ddd;font-size:11px;color:#777;">
        <strong>Disclaimer</strong><br>{$disclaimer}
    </div>
</div>
HTML;
    }

    public static function faultReportText($report) {
        $lines = [self::faultReportTitle($report), ''];
        foreach (self::faultReportContactRows($report) as $row) {
            $lines[] = $row['label'] . ': ' . $row['value'];
        }
        $lines[] = 'Date: ' . date('d/m/Y', strtotime($report['report_date']));
        $lines[] = 'Code: ' . ($report['stock_code'] ?? $report['job_number'] ?? 'N/A');
        $lines[] = 'Model: ' . trim(($report['device_brand'] ?? '') . ' ' . ($report['device_model'] ?? ''));
        $lines[] = 'Serial Number: ' . ($report['device_serial_number'] ?? 'N/A');
        $lines[] = '';
        $lines[] = 'To whom it may concern,';
        $lines[] = '';
        if (!empty($report['fault_description'])) { $lines[] = $report['fault_description']; $lines[] = ''; }
        if (!empty($report['diagnosis'])) { $lines[] = $report['diagnosis']; $lines[] = ''; }
        $findings = self::toBullets($report['cause_notes'] ?? '');
        if ($findings) {
            $lines[] = 'Findings:';
            foreach ($findings as $f) { $lines[] = '- ' . $f; }
            $lines[] = '';
        }
        if (!empty($report['is_netr'])) { $lines[] = 'Conclusion: The unit is not economically repairable.'; $lines[] = ''; }
        if (!empty($report['recommendation'])) { $lines[] = 'Recommendation:'; $lines[] = $report['recommendation']; $lines[] = ''; }
        if ($report['device_value']) { $lines[] = 'Device Value: R ' . number_format((float)$report['device_value'], 2); }
        if ($report['estimated_repair_cost']) { $lines[] = 'Estimated Repair Cost: R ' . number_format((float)$report['estimated_repair_cost'], 2); }
        $lines[] = '';
        $lines[] = ($report['technician_name'] ?? '');
        $lines[] = 'Technician | Burn Computers & Electronics';
        $lines[] = self::CONTACT['phone'];
        $lines[] = self::CONTACT['email'];
        $lines[] = '';
        $lines = array_merge($lines, self::dataLossDisclaimerTextLines());
        $lines[] = 'Disclaimer: ' . self::disclaimerText('fault_report');
        return implode("\n", $lines);
    }

    // Card-style layout (2026-08-11) matching the client's approved reference template
    // exactly: white letterhead, purple accent bar, client/device detail cards, purple
    // section headings, a recommendation callout, a value table and a verdict banner. The
    // reference was built for WeasyPrint (HTML/CSS) -- this host has no Python, so it's
    // reproduced here with SimplePdf's rect/text primitives instead of pulling in a new
    // Composer dependency untested against production.
    private static function faultInfoBoxPdf($pdf, $x, $y, $w, $heading, $rows, $midPurple) {
        [$mr, $mg, $mb] = $midPurple;
        $labelX = $x + 12;
        $valueX = $x + 95;
        $wrapWidth = max(14, (int)(($x + $w - 12 - $valueX) / 4.6));
        $lineH = 12;

        $rendered = [];
        $totalLines = 0;
        foreach ($rows as $r) {
            $lines = explode("\n", wordwrap((string)$r['value'], $wrapWidth, "\n", true));
            $rendered[] = ['label' => $r['label'], 'lines' => $lines];
            $totalLines += count($lines);
        }
        $boxH = 30 + $totalLines * $lineH + 8;

        $pdf->setFillColor(247, 244, 250);
        $pdf->rect($x, $y, $w, $boxH);
        $pdf->setTextColor($mr, $mg, $mb);
        $pdf->text($labelX, $y + 15, strtoupper($heading), 8, true);
        $pdf->setFillColor(227, 217, 238);
        $pdf->rect($x + 10, $y + 20, $w - 20, 1);

        $ry = $y + 34;
        foreach ($rendered as $row) {
            $pdf->setTextColor(110, 110, 110);
            $pdf->text($labelX, $ry, $row['label'], 8.5);
            $pdf->setTextColor(25, 25, 25);
            foreach ($row['lines'] as $i => $line) {
                $pdf->text($valueX, $ry, $line, 8.5, true);
                if ($i < count($row['lines']) - 1) $ry += $lineH;
            }
            $ry += $lineH;
        }
        $pdf->setTextColor(0, 0, 0);
        return $boxH;
    }

    public static function faultReportPdf($report) {
        $pdf = new SimplePdf();
        $darkPurple = [58, 29, 82];   // #3a1d52 -- main title, reference code, verdict banner
        $midPurple = [123, 63, 160];  // #7b3fa0 -- accent bar, section headings, box headings
        $lightBg = [247, 244, 250];   // #f7f4fa -- card/box backgrounds
        $lightLine = [227, 217, 238]; // #e3d9ee -- card dividers

        // Header: logo top-left, contact block top-right
        $logoWidth = 118;
        $pdf->setLogo(DocumentTheme::logoPath('fault_report'), 40, 16, $logoWidth);
        $pdf->setTextColor(...$darkPurple);
        $pdf->text(370, 28, 'Burn Computers & Electronics', 10.5, true);
        $pdf->setTextColor(90, 90, 90);
        $pdf->text(370, 41, 'IT & Microsoldering - Chip-Level Repairs', 8.5);
        $pdf->text(370, 53, self::CONTACT['phone'] . '   |   ' . self::CONTACT['email'], 8.5);
        $pdf->setTextColor(0, 0, 0);

        $pdf->setFillColor(...$midPurple);
        $pdf->rect(0, 78, 595.28, 4);

        $y = 108;
        $pdf->setTextColor(...$darkPurple);
        $pdf->text(40, $y, 'Fault Report', 19, true);
        $pdf->setTextColor(...$midPurple);
        $pdf->text(40, $y + 15, strtoupper('Diagnostic & Assessment Summary'), 8.5, true);

        $code = $report['stock_code'] ?? $report['job_number'] ?? 'N/A';
        $pdf->setTextColor(110, 110, 110);
        $pdf->text(400, $y - 12, 'Reference Code', 8);
        $pdf->setTextColor(...$darkPurple);
        $pdf->text(400, $y + 2, (string)$code, 13, true);
        $pdf->setTextColor(90, 90, 90);
        $pdf->text(400, $y + 16, 'Date: ' . date('d F Y', strtotime($report['report_date'])), 9);
        $pdf->setTextColor(0, 0, 0);

        $y += 18;
        $pdf->setFillColor(...$midPurple);
        $pdf->rect(40, $y, 515, 2);
        $y += 16;

        // Client Details / Device Details cards side by side
        $boxW = (515 - 18) / 2;
        $clientRows = self::faultReportContactRows($report);
        $deviceRows = [
            ['label' => 'Device Type', 'value' => $report['device_type'] ?? ''],
            ['label' => 'Model', 'value' => trim(($report['device_brand'] ?? '') . ' ' . ($report['device_model'] ?? ''))],
            ['label' => 'Serial Number', 'value' => $report['device_serial_number'] ?? 'N/A'],
            ['label' => 'Job Code', 'value' => $report['job_number'] ?? 'N/A'],
        ];
        $h1 = self::faultInfoBoxPdf($pdf, 40, $y, $boxW, 'Client Details', $clientRows, $midPurple);
        $h2 = self::faultInfoBoxPdf($pdf, 40 + $boxW + 18, $y, $boxW, 'Device Details', $deviceRows, $midPurple);
        $y += max($h1, $h2) + 14;

        $sectionHeading = function ($label) use ($pdf, &$y, $midPurple, $lightLine) {
            $pdf->setTextColor(...$midPurple);
            $pdf->text(40, $y, $label, 10.5, true);
            $y += 5;
            $pdf->setFillColor(...$lightLine);
            $pdf->rect(40, $y, 515, 1);
            $pdf->setTextColor(0, 0, 0);
            $y += 12;
        };

        $paragraph = function ($value) use ($pdf, &$y) {
            if (empty($value)) return;
            foreach (explode("\n", wordwrap((string)$value, 96, "\n", true)) as $line) {
                $pdf->text(40, $y, $line, 9.5);
                $y += 12;
            }
        };

        if (!empty($report['fault_description'])) {
            $sectionHeading('Reported Condition');
            $paragraph($report['fault_description']);
            $y += 8;
        }

        if (!empty($report['diagnosis'])) {
            $sectionHeading('Diagnostics Performed');
            $paragraph($report['diagnosis']);
            $y += 8;
        }

        $findings = self::toBullets($report['cause_notes'] ?? '');
        if ($findings) {
            $sectionHeading('Findings');
            foreach ($findings as $f) {
                foreach (explode("\n", wordwrap('- ' . $f, 96, "\n", true)) as $i => $line) {
                    $pdf->text($i === 0 ? 40 : 48, $y, $line, 9.5);
                    $y += 12;
                }
            }
            $y += 8;
        }

        if (!empty($report['recommendation'])) {
            $sectionHeading('Recommendation');
            $lines = explode("\n", wordwrap((string)$report['recommendation'], 86, "\n", true));
            $boxH = 14 + count($lines) * 12;
            $pdf->setFillColor(...$lightBg);
            $pdf->rect(40, $y, 515, $boxH);
            $pdf->setFillColor(...$midPurple);
            $pdf->rect(40, $y, 4, $boxH);
            $ly = $y + 13;
            foreach ($lines as $line) {
                $pdf->text(56, $ly, $line, 9.5);
                $ly += 12;
            }
            $y += $boxH + 12;
        }

        if ($report['device_value'] || $report['estimated_repair_cost']) {
            $pdf->setFillColor(...$lightBg);
            $pdf->rect(40, $y, 515, 40);
            $pdf->setFillColor(...$lightLine);
            $pdf->rect(40 + 257, $y + 7, 1, 26);
            $pdf->setTextColor(110, 110, 110);
            $pdf->text(52, $y + 14, strtoupper('Device Value'), 7.5, true);
            $pdf->text(52 + 257, $y + 14, strtoupper('Estimated Repair Cost'), 7.5, true);
            $pdf->setTextColor(...$darkPurple);
            $pdf->text(52, $y + 31, 'R ' . number_format((float)($report['device_value'] ?? 0), 2), 13, true);
            $pdf->text(52 + 257, $y + 31, 'R ' . number_format((float)($report['estimated_repair_cost'] ?? 0), 2), 13, true);
            $pdf->setTextColor(0, 0, 0);
            $y += 40 + 12;
        }

        if (!empty($report['verdict'])) {
            $pdf->setFillColor(...$darkPurple);
            $pdf->rect(40, $y, 515, 22);
            $pdf->setTextColor(243, 236, 249);
            $pdf->text(56, $y + 15, $report['verdict'], 10, true);
            $pdf->setTextColor(0, 0, 0);
            $y += 22 + 16;
        } else {
            $y += 8;
        }

        $pdf->setTextColor(...$darkPurple);
        $pdf->text(40, $y, (string)($report['technician_name'] ?? ''), 12, true);
        $pdf->setTextColor(90, 90, 90);
        $roleY = $y + 13;
        $pdf->text(40, $roleY, $report['technician_role'] ?: 'Technician | Burn Computers & Electronics', 9);
        $pdf->text(400, $y, self::CONTACT['phone'], 8.5);
        $pdf->text(400, $y + 13, self::CONTACT['email'], 8.5);
        $pdf->setTextColor(0, 0, 0);
        $y += 26;

        $y = self::footerAnchorPdf($pdf, $y, 150);
        $y = self::renderDataLossBoxPdf($pdf, $y);
        $y += 10;
        self::renderTermsPdf($pdf, $y, 'fault_report');

        return $pdf->output();
    }

    public static function faultReportPdfFilename($report) {
        return self::buildPdfFilename($report['customer_name'] ?? '', $report['stock_code'] ?? '', $report['report_number']);
    }

    // Job card: intake summary handed to staff/customer for a job -- device, status, intake
    // notes, and whatever repairs have been identified so far. $repairs is the plain array
    // RepairsController::list() already returns for this job.
    public static function jobCardPdf($job, $repairs = []) {
        [$r, $g, $b] = self::renderHeaderPdf($pdf = new SimplePdf(), 'job', "JOB CARD #{$job['job_number']}");

        $result = $job['result'] ?? '';
        $resultLabel = $result === 'fix' ? 'Fixed' : ($result === 'no-fix' ? 'Not Fixed' : ($result !== '' ? ucfirst(str_replace('-', ' ', $result)) : ''));
        $resultColor = $result === 'fix' ? [22, 163, 74] : ($result === 'no-fix' ? [220, 38, 38] : [100, 100, 100]);

        $infoItems = [];
        // Stock code is the customer-facing identifier (pawn-shop customers etc. quote it, not
        // the job number) -- shown prominently on the printed card as it already is on the Jobs
        // list, not just tucked into the header alongside the job number.
        if (!empty($job['stock_code'])) {
            $infoItems[] = ['label' => 'Stock Code', 'value' => $job['stock_code']];
        }
        $infoItems[] = ['label' => 'Intake Date', 'value' => $job['intake_date'] ?? ''];
        if ($resultLabel !== '') {
            $infoItems[] = ['label' => 'Result', 'value' => $resultLabel, 'color' => $resultColor];
        }
        $y = self::renderCustomerBlockPdf($pdf, 100, $job);
        $y = self::renderInfoPanelPdf($pdf, $y, $infoItems);

        $device = trim(($job['device_brand'] ?? '') . ' ' . ($job['device_model'] ?? ''));
        if (trim(str_replace(['*', ' '], '', $device)) === '') $device = '';
        $device .= ($device !== '' && !empty($job['device_serial_number'])) ? ' (S/N: ' . $job['device_serial_number'] . ')' : '';
        $complaint = trim((string)($job['customer_complaint'] ?? ''));
        $recommendation = trim((string)($job['shop_recommendation'] ?? ''));

        $hasDetails = $device !== '' || $complaint !== '' || $recommendation !== '' || $resultLabel !== '';
        if ($hasDetails) {
            $y = self::renderSectionLabelPdf($pdf, $y, 'Device & Job Details');
            if ($device !== '') $y = self::renderDetailRowPdf($pdf, $y, 'Device', $device);
            if ($complaint !== '') $y = self::renderDetailRowPdf($pdf, $y, 'Fault Reported', $complaint);
            if ($recommendation !== '') $y = self::renderDetailRowPdf($pdf, $y, 'Shop Found', $recommendation);
            if ($resultLabel !== '') $y = self::renderDetailRowPdf($pdf, $y, 'Result', $resultLabel);
            $y += 6;
        }

        // Negligence warning banner
        if (($job['negligence'] ?? '') === 'customer') {
            $y = self::renderNegligenceBoxPdf($pdf, $y);
        }

        if (!empty($job['intake_notes'])) {
            $y = self::renderSectionLabelPdf($pdf, $y, 'Intake Notes');
            foreach (explode("\n", wordwrap((string)$job['intake_notes'], 95, "\n", true)) as $line) {
                $pdf->text(40, $y, $line, 9);
                $y += 12;
            }
            $y += 10;
        }

        // Identified Repairs — no amounts shown (staff intake card, not a quote/invoice).
        $y = self::renderSectionLabelPdf($pdf, $y, 'Identified Repairs');
        if (!empty($repairs)) {
            $drawRepairsHeader = function () use ($pdf, $r, $g, $b, &$y) {
                $pdf->setFillColor($r, $g, $b);
                $pdf->rect(40, $y, 515, 20);
                $pdf->setTextColor(255, 255, 255);
                $pdf->text(46, $y + 14, 'Description', 9, true);
                $pdf->text(440, $y + 14, 'Category', 9, true);
                $pdf->text(490, $y + 14, 'Severity', 9, true);
                $y += 30;
                $pdf->setTextColor(0, 0, 0);
            };
            $drawRepairsHeader();
            foreach ($repairs as $repair) {
                $descLines = explode("\n", wordwrap((string)($repair['fault_description'] ?? ''), 65, "\n", true));
                $rowHeight = count($descLines) * 12 + 6;
                if ($y + $rowHeight > 750) {
                    $pdf->newPage();
                    $y = 50;
                    $drawRepairsHeader();
                }
                $pdf->text(440, $y, ucfirst((string)($repair['fault_category'] ?? '-')), 9);
                $pdf->text(490, $y, ucfirst((string)($repair['fault_severity'] ?? '-')), 9);
                foreach ($descLines as $line) {
                    $pdf->text(46, $y, $line, 9);
                    $y += 12;
                }
                $y += 6;
            }
        } else {
            $pdf->text(40, $y, 'No repairs identified yet.', 9);
            $y += 20;
        }
        $y += 10;

        $y = self::footerAnchorPdf($pdf, $y);
        $y = self::renderDataLossBoxPdf($pdf, $y);
        $y += 10;
        self::renderTermsPdf($pdf, $y, 'job');

        return $pdf->output();
    }

    public static function jobCardPdfFilename($job) {
        return self::buildPdfFilename($job['customer_name'] ?? '', $job['stock_code'] ?? '', $job['job_number']);
    }

    // Checklists: hardware diagnostic scans from BurnSpec/BurnMaxSpec. $checklist must
    // include the 'parsed' key produced by ChecklistsController::parsePayload().
    public static function checklistHtml($checklist) {
        $theme = DocumentTheme::get('checklist');
        $logoUrl = DocumentTheme::logoUrl('checklist');
        $color = $theme['hex'];
        $p = $checklist['parsed'] ?? [];
        $number = htmlspecialchars($checklist['checklist_number']);
        $device = htmlspecialchars(trim(($checklist['brand'] ?? '') . ' ' . ($checklist['model'] ?? '')));
        $serial = htmlspecialchars($checklist['serial'] ?? '');
        $serialText = $serial ? " (Serial: $serial)" : '';
        $jobNumber = htmlspecialchars($checklist['job_number'] ?? '-');
        $disclaimer = htmlspecialchars(self::disclaimerText('checklist'));
        $dataLossBox = self::dataLossDisclaimerHtml();

        $specsRows = '';
        $specMap = [
            'CPU' => $p['cpu'], 'GPU' => $p['gpu'], 'RAM' => $p['ram'], 'RAM Health' => self::checklistAnswerFor($p, 'RAM tested and stable (no errors)'),
            'Storage' => $p['storage'], 'Storage Health' => self::storageHealthSummary($p),
            'OS' => $p['os'], 'Battery Health' => $p['battery_health'], 'Battery Wear' => isset($p['battery_wear']) ? $p['battery_wear'] . '%' : null,
            'Battery Cycles' => $p['battery_cycles'], 'Battery Est. Runtime' => $p['battery_estimated_runtime'],
            'BIOS' => $p['bios'], 'TPM' => $p['tpm'], 'Secure Boot' => $p['secure_boot'],
            'BitLocker' => $p['bitlocker'], 'Antivirus' => $p['antivirus'], 'MS Office' => $p['office'],
        ];
        foreach ($specMap as $label => $value) {
            if ($value === null || $value === '') continue;
            $specsRows .= "<tr><td style='padding:4px;color:#666;'>" . htmlspecialchars($label) . "</td><td style='padding:4px;'>" . htmlspecialchars((string)$value) . "</td></tr>";
        }

        // See IssueTranslator::shouldApply() -- applies to any well-formed CL-NNNNNN checklist.
        // Must run before grouping: strips raw "V3: ..." internal fields out of what a customer
        // sees, promoting a genuine "Not Economical to Repair" verdict into the issues list.
        $translateIssues = IssueTranslator::shouldApply($checklist['customer_id'] ?? null, $checklist['checklist_number'] ?? null);
        $checklistItemsForDisplay = $p['checklist_items'] ?? [];
        if ($translateIssues) {
            $filtered = IssueTranslator::filterChecklistDataForCustomer($checklistItemsForDisplay);
            $checklistItemsForDisplay = $filtered['items'];
            if ($filtered['extra_issues']) {
                $p['issues'] = array_merge($p['issues'] ?? [], $filtered['extra_issues']);
            }
        }

        $itemsSectionInner = '';
        $groups = ChecklistGroups::groupItems($checklistItemsForDisplay);
        foreach ($groups as $group) {
            $rows = '';
            foreach ($group['rows'] as $row) {
                $answerStr = (string)$row['answer'];
                $badgeColor = stripos($answerStr, 'pass') !== false ? '#16a34a' : (stripos($answerStr, 'fail') !== false ? '#dc2626' : '#6b7280');
                $rows .= "<tr><td style='padding:4px;border-bottom:1px solid #eee;'>" . htmlspecialchars($row['question']) . "</td>"
                    . "<td style='padding:4px;border-bottom:1px solid #eee;color:$badgeColor;font-weight:bold;'>" . htmlspecialchars($answerStr) . "</td></tr>";
            }
            $groupColor = $group['color'];
            $itemsSectionInner .= "<h4 style='color:$groupColor;margin:12px 0 4px;'>" . htmlspecialchars($group['title']) . "</h4>"
                . "<table style='width:100%;border-collapse:collapse;'>$rows</table>";
        }

        $issueRows = '';
        foreach ((array)($p['issues'] ?? []) as $issue) {
            $rawItem = (string)($issue['item'] ?? '');
            $isFeeLine = strcasecmp(trim($rawItem), 'Checklist') === 0;
            if ($translateIssues && !$isFeeLine) {
                $item = htmlspecialchars($issue['customer_label'] ?? IssueTranslator::translate($rawItem, (string)($issue['note'] ?? '')));
                $note = '';
            } else {
                $item = htmlspecialchars($rawItem);
                $note = htmlspecialchars((string)($issue['note'] ?? ''));
            }
            $priceLabel = ($translateIssues && !$isFeeLine) ? IssueTranslator::priceLabel($issue['price'] ?? null) : null;
            $price = htmlspecialchars($priceLabel ?? self::formatIssuePrice($issue['price'] ?? null));
            $issueRows .= "<tr><td style='padding:4px;border-bottom:1px solid #eee;'>$item</td><td style='padding:4px;border-bottom:1px solid #eee;'>$note</td><td style='padding:4px;border-bottom:1px solid #eee;text-align:right;'>$price</td></tr>";
        }

        $issuesTitle = $translateIssues ? 'Rough Estimated Quotes' : 'Issues Found';
        $specsSection = $specsRows ? "<h3 style='color:$color;'>Hardware Specs</h3><table style='width:100%;border-collapse:collapse;'>$specsRows</table>" : '';
        $itemsSection = $itemsSectionInner ? "<h3 style='color:$color;margin-top:20px;'>Checklist Items</h3>$itemsSectionInner" : '';
        $issuesSection = $issueRows ? "<h3 style='color:$color;margin-top:20px;'>$issuesTitle</h3><table style='width:100%;border-collapse:collapse;'><tr style='background:#f3f4f6;'><th style='text-align:left;padding:4px;'>Item</th><th style='text-align:left;padding:4px;'>Note</th><th style='text-align:right;padding:4px;'>Price</th></tr>$issueRows</table>" : '';

        return <<<HTML
<div style="font-family:Arial,sans-serif;color:#222;max-width:600px;margin:0 auto;">
    <div style="border-bottom:4px solid {$color};padding-bottom:12px;margin-bottom:16px;">
        <img src="{$logoUrl}" alt="Burn Computers" style="max-height:60px;">
    </div>
    <h2 style="color:{$color};margin-top:0;">Checklist {$number}</h2>
    <p><strong>Job #:</strong> {$jobNumber}<br>
       <strong>Device:</strong> {$device}{$serialText}</p>
    {$specsSection}
    {$itemsSection}
    {$issuesSection}
    <p style="margin-top:24px;color:#666;font-size:13px;">Burn Computers</p>
    {$dataLossBox}
    <div style="margin-top:24px;padding-top:16px;border-top:1px solid #ddd;font-size:11px;color:#777;">
        <strong>Disclaimer</strong><br>{$disclaimer}
    </div>
</div>
HTML;
    }

    public static function checklistText($checklist) {
        $p = $checklist['parsed'] ?? [];
        $lines = ["Checklist {$checklist['checklist_number']}", ''];
        $lines[] = 'Job #: ' . ($checklist['job_number'] ?? '-');
        $lines[] = 'Device: ' . trim(($checklist['brand'] ?? '') . ' ' . ($checklist['model'] ?? ''));
        $lines[] = '';
        foreach (['cpu' => 'CPU', 'ram' => 'RAM', 'storage' => 'Storage', 'battery_health' => 'Battery Health'] as $key => $label) {
            if (!empty($p[$key])) $lines[] = "$label: {$p[$key]}";
        }
        $lines[] = '';
        foreach (ChecklistGroups::groupItems($p['checklist_items'] ?? []) as $group) {
            $lines[] = strtoupper($group['title']);
            foreach ($group['rows'] as $row) {
                $lines[] = "- {$row['question']}: {$row['answer']}";
            }
            $lines[] = '';
        }
        $lines = array_merge($lines, self::dataLossDisclaimerTextLines());
        $lines[] = 'Disclaimer: ' . self::disclaimerText('checklist');
        return implode("\n", $lines);
    }

    public static function checklistPdf($checklist) {
        $p = $checklist['parsed'] ?? [];

        // logo-green.png is a taller image (390x260) than the other logo variants (390x176) --
        // a narrower display width here keeps its rendered height consistent with the rest
        // instead of extending past the color bar at y=86.
        [$r, $g, $b] = self::renderHeaderPdf($pdf = new SimplePdf(), 'checklist', "CHECKLIST #{$checklist['checklist_number']}", 95);

        $device = trim(($checklist['brand'] ?? '') . ' ' . ($checklist['model'] ?? ''));
        $y = self::renderInfoPanelPdf($pdf, 100, [
            ['label' => 'Job #', 'value' => $checklist['job_number'] ?? '-'],
            ['label' => 'Device', 'value' => $device],
            ['label' => 'Serial', 'value' => $checklist['serial'] ?? '-'],
        ]);

        // PDF is a simplified customer-facing summary — health ratings only, no raw
        // wear%/cycle-count numbers (those stay in-app and in the email body).
        $specMap = [
            'CPU' => $p['cpu'], 'GPU' => $p['gpu'], 'RAM' => $p['ram'], 'Storage' => $p['storage'],
            'OS' => $p['os'],
            'Battery Health' => $p['battery_health'],
            'RAM Health' => self::checklistAnswerFor($p, 'RAM tested and stable (no errors)'),
            'Storage Health' => self::storageHealthSummary($p),
        ];
        $hasSpecs = false;
        foreach ($specMap as $label => $value) {
            if ($value === null || $value === '') continue;
            $hasSpecs = true;
            $pdf->text(40, $y, "$label: $value", 8);
            $y += 12;
        }
        if ($hasSpecs) $y += 8;

        // See IssueTranslator::shouldApply() -- applies to any well-formed CL-NNNNNN checklist.
        // Must run before grouping: strips raw "V3: ..." internal fields out of what a customer
        // sees, promoting a genuine "Not Economical to Repair" verdict into the issues list.
        $translateIssues = IssueTranslator::shouldApply($checklist['customer_id'] ?? null, $checklist['checklist_number'] ?? null);
        $checklistItemsForDisplay = $p['checklist_items'] ?? [];
        if ($translateIssues) {
            $filtered = IssueTranslator::filterChecklistDataForCustomer($checklistItemsForDisplay);
            $checklistItemsForDisplay = $filtered['items'];
            if ($filtered['extra_issues']) {
                $p['issues'] = array_merge($p['issues'] ?? [], $filtered['extra_issues']);
            }
        }

        // Real pagination -- a long checklist (many groups/rows) flows onto extra pages
        // instead of being silently truncated; each group's colored header is redrawn at
        // the top of a continuation page so a reader can tell which group they're in.
        $bottomMargin = 780;
        $groups = ChecklistGroups::groupItems($checklistItemsForDisplay);
        foreach ($groups as $group) {
            [$gr, $gg, $gb] = self::hexToRgb($group['color']);
            $drawGroupHeader = function () use ($pdf, $gr, $gg, $gb, $group, &$y) {
                $pdf->setFillColor($gr, $gg, $gb);
                $pdf->rect(40, $y, 515, 18);
                $pdf->setTextColor(255, 255, 255);
                $pdf->text(46, $y + 13, $group['title'], 8, true);
                $y += 28;
                $pdf->setTextColor(0, 0, 0);
            };
            if ($y + 28 > $bottomMargin) { $pdf->newPage(); $y = 50; }
            $drawGroupHeader();
            foreach ($group['rows'] as $row) {
                if ($y + 13 > $bottomMargin) { $pdf->newPage(); $y = 50; $drawGroupHeader(); }
                $pdf->text(46, $y, substr($row['question'], 0, 78), 7);
                $pdf->text(500, $y, (string)$row['answer'], 7, true);
                $y += 13;
            }
            $y += 8;
        }

        $issues = (array)($p['issues'] ?? []);
        if ($issues) {
            $drawIssuesHeader = function () use ($pdf, $r, $g, $b, &$y, $translateIssues) {
                $pdf->setFillColor($r, $g, $b);
                $pdf->rect(40, $y, 515, 18);
                $pdf->setTextColor(255, 255, 255);
                $pdf->text(46, $y + 13, $translateIssues ? 'Rough Estimated Quotes' : 'Issues Found', 9, true);
                $y += 26;
                $pdf->setTextColor(0, 0, 0);
            };
            if ($y + 26 > $bottomMargin) { $pdf->newPage(); $y = 50; }
            $drawIssuesHeader();
            foreach ($issues as $issue) {
                if ($y + 12 > $bottomMargin) { $pdf->newPage(); $y = 50; $drawIssuesHeader(); }
                $rawItem = (string)($issue['item'] ?? '');
                $note = (string)($issue['note'] ?? '');
                $isFeeLine = strcasecmp(trim($rawItem), 'Checklist') === 0;
                if ($translateIssues && !$isFeeLine) {
                    $label = $issue['customer_label'] ?? IssueTranslator::translate($rawItem, $note);
                } else {
                    $label = $note !== '' ? "$rawItem — $note" : $rawItem;
                }
                $priceLabel = ($translateIssues && !$isFeeLine) ? IssueTranslator::priceLabel($issue['price'] ?? null, true) : null;
                $price = $priceLabel ?? self::formatIssuePrice($issue['price'] ?? null);
                $pdf->text(46, $y, substr($label, 0, 70), 8);
                $pdf->text(500, $y, $price, 8);
                $y += 12;
            }
        }
        $y += 10;

        $y = self::footerAnchorPdf($pdf, $y);
        $y = self::renderDataLossBoxPdf($pdf, $y);
        $y += 10;
        self::renderTermsPdf($pdf, $y, 'checklist');

        return $pdf->output();
    }

    public static function checklistPdfFilename($checklist) {
        return self::buildPdfFilename($checklist['customer_name'] ?? '', $checklist['stock_number'] ?? '', $checklist['checklist_number']);
    }
}
?>
