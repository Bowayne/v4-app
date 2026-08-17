<?php
// Per-document-type branding: same layout/edit experience everywhere, just a
// different color + logo skin per document type (per the original V4 spec).
class DocumentTheme {
    const THEMES = [
        'invoice'        => ['label' => 'Invoice',        'color' => [220, 38, 38],  'hex' => '#dc2626', 'logo' => 'logo-red.png'],
        'quote'          => ['label' => 'Quote',           'color' => [234, 88, 12],  'hex' => '#ea580c', 'logo' => 'logo-orange.png'],
        'job'            => ['label' => 'Job Card',        'color' => [37, 99, 235],  'hex' => '#2563eb', 'logo' => 'logo-blue.png'],
        'delivery_note'  => ['label' => 'Delivery Note',   'color' => [13, 148, 136], 'hex' => '#0d9488', 'logo' => 'logo-teal.png'],
        // Fault reports use a bespoke card-style layout (see DocumentRenderer::faultReportPdf)
        // matching the client's approved reference template exactly, which ships with the same
        // distressed-wordmark logo already used by every other doc type -- switched back to
        // logo-purple.png (2026-08-11) after the template superseded an earlier letter-style
        // redesign that had used a bespoke cursive signature logo instead.
        'fault_report'   => ['label' => 'Fault Report',    'color' => [147, 51, 234], 'hex' => '#9333ea', 'logo' => 'logo-purple.png'],
        // No color was specified for checklists in the original spec — green chosen
        // as a neutral fit for a hardware-diagnostic "pass/fail" report.
        'checklist'      => ['label' => 'Checklist',        'color' => [22, 163, 74],  'hex' => '#16a34a', 'logo' => 'logo-green.png'],
        'statement'      => ['label' => 'Statement of Account', 'color' => [51, 65, 85], 'hex' => '#334155', 'logo' => 'logo-blue.png'],
        // Signed at intake (walk-in, posted, or standard drop-off) -- deliberately neutral
        // slate rather than any color already tied to a financial document type.
        'disclaimer'     => ['label' => 'Customer Disclaimer & Consent', 'color' => [51, 65, 85], 'hex' => '#334155', 'logo' => 'logo-blue.png'],
    ];

    public static function get($type) {
        return self::THEMES[$type] ?? self::THEMES['invoice'];
    }

    public static function logoPath($type) {
        return __DIR__ . '/../assets/logo/' . self::get($type)['logo'];
    }

    public static function logoUrl($type) {
        // Hosted as a static file under the frontend's public/ dir
        return 'https://www.burncomputers.co.za/v4/logo/' . self::get($type)['logo'];
    }
}
?>
