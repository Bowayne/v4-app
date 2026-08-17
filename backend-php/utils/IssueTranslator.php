<?php
// Turns a checklist issue's raw technician item/note (free text, inconsistent phrasing --
// e.g. "Housing/palmrest free of discoloration, cracks, scuff marks or broken pieces" /
// "scratches") into one short, customer-facing phrase (e.g. "Housing/Palmrest Marks and
// Scratches"). Rule-based on purpose: predictable and free, at the cost of only covering
// phrasing it's been taught -- unmatched notes fall back to a Title-Cased, truncated version
// of the technician's own note rather than silently disappearing.
//
// Used only for what a customer actually reads (portal checklist page, emailed/printed
// checklist PDF) -- the staff web view and edit form keep the raw item/note, since staff
// wrote those and rely on the precise wording for their own reference.
class IssueTranslator {
    // Longest/most specific patterns first, since a substring match stops at the first hit
    // (e.g. "Screen Marks" must be caught before the generic "Screen" fallback below it).
    const PART_PATTERNS = [
        'screen marks' => 'Screen',
        'housing' => 'Housing/Palmrest',
        'palmrest' => 'Housing/Palmrest',
        'liquid damage' => 'Liquid Damage',
        'missing screw' => 'Screws',
        'missing rubber' => 'Rubber Feet',
        'no hdd' => 'Hard Drive',
        'hard drive' => 'Hard Drive',
        'hdd' => 'Hard Drive',
        'wi-fi' => 'Wi-Fi',
        'wifi' => 'Wi-Fi',
        'bluetooth' => 'Bluetooth',
        'webcam' => 'Webcam',
        'battery' => 'Battery',
        'keyboard' => 'Keyboard',
        'trackpad' => 'Trackpad',
        'touchpad' => 'Trackpad',
        'hinge' => 'Hinge',
        'power btn' => 'Power Button',
        'power button' => 'Power Button',
        'cmos' => 'CMOS Battery',
        'screen' => 'Screen',
    ];

    // Checked in order against the note text -- first match wins, so "missing" (most
    // unambiguous) is checked before broader categories like "broken".
    const STATUS_PATTERNS = [
        'missing' => '/\b(missing|no\s+(screws|rubber|bottom))\b/i',
        'broken' => '/\b(broken|faulty|dead|non[- ]?functiona?l|not\s+working|no\s+fix|needs?\s+(replacement|repair)|cracked|damaged|wrong)\b/i',
        'marks' => '/\b(marks?|scratch(es)?|spots?|dots?|blotch(es)?|ghost(ing)?|discolor(ation)?|stains?|lines?)\b/i',
        'weak' => '/\b(weak|high\s+cycle|monitor\s+runtime|issues?\s+after|at\s+50%)\b/i',
        'sticky' => '/\b(sticky|loose|glued)\b/i',
    ];

    // Only these two parts (main battery, CMOS/clock battery): a laptop with a bad battery
    // still runs fine on AC power, so it's never phrased as "broken" -- only ever "weak" /
    // needing replacement, regardless of how strongly worded the technician's note is
    // ("faulty", "dead", "needs replacement" all mean the same thing for a battery: replace it).
    const BATTERY_PARTS = ['Battery', 'CMOS Battery'];

    public static function translate($item, $note) {
        $item = trim((string)$item);
        $note = trim((string)$note);
        if ($item === '') return $note !== '' ? self::titleCaseTruncate($note) : '';

        $part = self::mapPart($item);

        if (in_array($part, self::BATTERY_PARTS, true) && $note !== '') {
            return "Weak {$part}";
        }

        // An antenna is an add-on, not required for the feature to work at all -- "missing",
        // never "broken", regardless of how the note phrases it (incl. the common "antena" typo).
        if (preg_match('/\bantenn?a\b/i', $note)) {
            return "Missing {$part} Antenna";
        }

        $status = self::mapStatus($note);

        // Absence phrased as the item name itself (e.g. "No Hdd", "Missing Rubbers") rather
        // than in the note -- treat as missing even if the note text (e.g. "Used Test Hdd",
        // "Rubbers") didn't itself carry a missing-type keyword.
        if (!$status && (stripos($item, 'no ') === 0 || stripos($item, 'missing') === 0)) $status = 'missing';

        if ($status === 'missing') return "Missing {$part}";
        if ($status === 'broken') return "Broken {$part}";
        if ($status === 'marks') return $part === 'Screen' ? 'Screen Marks and Dots' : "{$part} Marks and Scratches";
        if ($status === 'weak') return "{$part} Needs Attention";
        if ($status === 'sticky') return "Sticky {$part}";

        if (strcasecmp($part, 'Liquid Damage') === 0 && stripos($note, 'clean') !== false) {
            return 'Previous Liquid Damage (Cleaned)';
        }

        return $note !== '' ? self::titleCaseTruncate($note) : "{$part} Issue";
    }

    // Shop-wide now (was a Cool_Ninja-only trial) -- applies to every checklist with a
    // properly-formed CL-NNNNNN number. Note this is purely about translation eligibility;
    // it's independent of the separate policy that CL-000000-CL-000100 is reserved for
    // Cool_Ninja specifically (a numbering-assignment rule, not a translation-scope rule).
    public static function shouldApply($customerId, $checklistNumber) {
        return (bool)preg_match('/^CL-\d{6}$/', (string)$checklistNumber);
    }

    // Shown in the price column instead of a bare "-" when an issue was never priced --
    // in practice that almost always means it wasn't worth quoting a repair for, so the
    // device is being sold/kept as-is rather than the customer being left wondering why
    // there's no number there. $compact is for the PDF's fixed-width price column (page is
    // 595pt wide, this text starts at x=500 -- the full phrase would run off the page).
    public static function priceLabel($price, $compact = false) {
        if ($price === null || $price === '') {
            return $compact ? 'Sold As-Is' : 'Not Economical to Fix (As-Is)';
        }
        return null; // signals the caller to fall through to its normal price formatter
    }

    // V3-imported checklists sometimes carry raw internal fields (e.g. "V3: As Is Value",
    // "V3: Sell Value") that leaked into the customer-facing "Checklist Items" list as
    // meaningless jargon. Strips every "V3: ..." key from what a customer sees; the one
    // exception is a "Not Economical to Repair" verdict, which is a real finding worth
    // surfacing -- promoted into a Rough Estimated Quotes line instead (price left null so
    // priceLabel() renders the same "Not Economical to Fix (As-Is)" wording used everywhere
    // else for that verdict). Everything else V3-specific (raw currency valuations, sell
    // prices) is shop-internal pricing reference, not a repair quote -- simply omitted.
    public static function filterChecklistDataForCustomer($checklistData) {
        if (!is_array($checklistData)) return ['items' => $checklistData, 'extra_issues' => []];
        $items = [];
        $extraIssues = [];
        foreach ($checklistData as $key => $value) {
            if (stripos((string)$key, 'V3:') === 0) {
                if (empty($extraIssues) && strcasecmp(trim((string)$value), 'Not Economical to Repair') === 0) {
                    $extraIssues[] = ['item' => 'Overall Device Condition', 'note' => '', 'price' => null, 'customer_label' => 'Overall Device Condition'];
                }
                continue;
            }
            $items[$key] = $value;
        }
        return ['items' => $items, 'extra_issues' => $extraIssues];
    }

    private static function mapPart($item) {
        $lower = strtolower($item);
        foreach (self::PART_PATTERNS as $pattern => $part) {
            if (strpos($lower, $pattern) !== false) return $part;
        }
        return self::titleCaseTruncate($item, 24);
    }

    private static function mapStatus($note) {
        if ($note === '') return null;
        foreach (self::STATUS_PATTERNS as $status => $regex) {
            if (preg_match($regex, $note)) return $status;
        }
        return null;
    }

    private static function titleCaseTruncate($text, $maxLen = 40) {
        $text = ucwords(strtolower($text));
        return strlen($text) > $maxLen ? rtrim(substr($text, 0, $maxLen)) . '…' : $text;
    }
}
