<?php
// Rule-matching classifier + internal-transfer detector for accounting_transactions.
// Pure logic against the DB -- no HTTP concerns, called from controllers.

class AccountingClassifier {

    // Returns an outcome array or null if no active rule matches this transaction.
    // $rules must already be ordered by priority DESC, id ASC (caller's responsibility,
    // see AccountingRulesController::activeRulesOrdered()).
    public static function match($transaction, $rules) {
        foreach ($rules as $rule) {
            if (self::ruleMatches($rule, $transaction)) {
                return [
                    'category_id' => $rule['category_id'],
                    'business_percent' => $rule['business_percent'], // may be null -> resolve against category default
                    'explanation' => $rule['explanation_template'],
                    'transaction_type' => $rule['transaction_type'],
                    'matched_rule_id' => $rule['id'],
                ];
            }
        }
        return null;
    }

    private static function ruleMatches($rule, $t) {
        // amount_sign lets the same description mean different things depending on
        // direction -- e.g. a business's own "BALANCE" line is business income when money
        // comes in, but an internal transfer to a credit facility when money goes out.
        // Confirmed real need 2026-08-09: no description-text distinction exists between
        // the two cases (unlike "Interest Charged" vs "Interest Received", which have
        // different wording and needed no sign check).
        if (!empty($rule['amount_sign'])) {
            $amount = (float)$t['amount'];
            if ($rule['amount_sign'] === 'positive' && $amount <= 0) return false;
            if ($rule['amount_sign'] === 'negative' && $amount >= 0) return false;
        }

        switch ($rule['match_type']) {
            case 'description_contains':
                return stripos($t['description'], $rule['match_value']) !== false;
            case 'exact_description':
                return strcasecmp(trim($t['description']), trim($rule['match_value'])) === 0;
            case 'bank_category_equals':
                return $t['bank_category'] !== null && strcasecmp($t['bank_category'], $rule['match_value']) === 0;
            case 'bank_parent_category_equals':
                return $t['bank_parent_category'] !== null && strcasecmp($t['bank_parent_category'], $rule['match_value']) === 0;
            default:
                return false;
        }
    }

    // The business_percent actually stamped onto a transaction: rule override, else
    // the category's own default, else null (meaning "use business_personal as 100/0").
    public static function resolveBusinessPercent($pdo, $categoryId, $ruleOverridePercent) {
        if ($ruleOverridePercent !== null) return $ruleOverridePercent;
        if (!$categoryId) return null;
        $stmt = $pdo->prepare("SELECT default_business_percent FROM accounting_categories WHERE id = ?");
        $stmt->execute([$categoryId]);
        $row = $stmt->fetch();
        return $row ? $row['default_business_percent'] : null;
    }

    // A category assignment must also update the transaction's own business_personal
    // flag -- confirmed via live testing that skipping this leaves business_personal at
    // its pre-classification default ('unknown'), which makes the summary's business/
    // personal split silently sum to NULL for every rule-classified row (COALESCE falls
    // through the CASE with no matching business_personal value). The frontend's manual
    // classify path already looked this up; runClassifier()/reapply() did not.
    public static function categoryBusinessPersonal($pdo, $categoryId) {
        if (!$categoryId) return null;
        $stmt = $pdo->prepare("SELECT business_personal FROM accounting_categories WHERE id = ?");
        $stmt->execute([$categoryId]);
        $row = $stmt->fetch();
        return $row ? $row['business_personal'] : null;
    }

    // Looks a category up by exact name. Used instead of hardcoded ids so this keeps
    // working if categories get edited/recreated -- returns null (and the caller should
    // fall back sensibly) if the expected seed category was renamed or deleted.
    public static function categoryIdByName($pdo, $name) {
        $stmt = $pdo->prepare("SELECT id FROM accounting_categories WHERE name = ? LIMIT 1");
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        return $row ? (int)$row['id'] : null;
    }

    // Tier-1 internal-transfer/loan-pairing detection ONLY -- validated against real data
    // (2026-08-08 session): same calendar day (+-2), equal-and-opposite amount, different
    // bank account, AND a shared keyword signal ("transfer" on both sides, or "loan" on
    // both sides). Real testing found 45/62 amount+date-only candidates were genuine and
    // 17/62 were coincidental unrelated transactions with no text correlation -- anything
    // without the shared-keyword signal is deliberately left unlinked, not auto-tagged.
    //
    // The two keyword tiers get different treatment, both by explicit user request
    // (2026-08-09) and because they mean different things to an accountant:
    //   - "transfer" pairs (Capitec-to-Capitec between debit/savings/credit-card, or any
    //     future account of either bank) are pure internal money movement -> generic
    //     Internal Transfer category, excluded from personal tax entirely.
    //   - "loan" pairs are cross-bank Burn Computers <-> owner loan movements -> categorized
    //     by direction using accounting_bank_accounts.is_business (NOT hardcoded account
    //     numbers, so this keeps working if more Capitec savings or FNB accounts are added
    //     later): business side paying out = Loan Repayment - Capital, business side
    //     receiving = Loan Received. If a pair has zero or two business-flagged sides
    //     (ambiguous), it falls back to the generic Internal Transfer treatment rather
    //     than guessing a direction.
    // Only touches transactions not already linked (is_internal_transfer = 0).
    public static function detectTransfers($pdo) {
        $stmt = $pdo->query("
            SELECT t.id, t.bank_account_id, t.posting_date, t.amount, t.description, ba.is_business
            FROM accounting_transactions t
            JOIN accounting_bank_accounts ba ON t.bank_account_id = ba.id
            WHERE t.is_internal_transfer = 0 AND t.deleted_at IS NULL AND t.amount != 0
            ORDER BY t.posting_date ASC, t.id ASC
        ");
        $txns = $stmt->fetchAll();
        $n = count($txns);
        $used = [];
        $linked = 0;

        $internalTransferCatId = self::categoryIdByName($pdo, 'Internal Transfer');
        $loanReceivedCatId = self::categoryIdByName($pdo, 'Loan Received');
        $loanRepaymentCatId = self::categoryIdByName($pdo, 'Loan Repayment - Capital');

        $updateTransfer = $pdo->prepare("
            UPDATE accounting_transactions
            SET is_internal_transfer = 1, linked_transaction_id = ?, business_personal = 'transfer',
                transaction_type = 'INTERNAL_TRANSFER', classification_source = 'rule',
                burn_category_id = COALESCE(?, burn_category_id)
            WHERE id = ?
        ");
        $updateLoanBusinessSide = $pdo->prepare("
            UPDATE accounting_transactions
            SET is_internal_transfer = 1, linked_transaction_id = ?, business_personal = 'business',
                transaction_type = ?, classification_source = 'rule',
                burn_category_id = COALESCE(?, burn_category_id)
            WHERE id = ?
        ");

        for ($i = 0; $i < $n; $i++) {
            if (isset($used[$i])) continue;
            for ($j = $i + 1; $j < $n; $j++) {
                if (isset($used[$j])) continue;
                $a = $txns[$i]; $b = $txns[$j];
                if ($a['bank_account_id'] == $b['bank_account_id']) continue;
                if (abs(((float)$a['amount']) + ((float)$b['amount'])) > 0.01) continue;

                $daysDiff = abs((strtotime($a['posting_date']) - strtotime($b['posting_date'])) / 86400);
                if ($daysDiff > 2) continue;

                $descA = strtolower($a['description']);
                $descB = strtolower($b['description']);
                $bothTransfer = strpos($descA, 'transfer') !== false && strpos($descB, 'transfer') !== false;
                $bothLoan = strpos($descA, 'loan') !== false && strpos($descB, 'loan') !== false;
                if (!$bothTransfer && !$bothLoan) continue;

                $businessSides = array_filter([$a, $b], fn($t) => (int)$t['is_business'] === 1);

                if ($bothLoan && count($businessSides) === 1) {
                    // Only the business-side leg gets the loan category + 'business' flag.
                    // The personal-side leg is just a plain internal transfer -- it's the
                    // SAME real-world cash movement viewed from the other account, not a
                    // second loan event. Tagging both sides 'business' with a loan category
                    // was tried first and made every pair net to exactly zero in the
                    // summary (mirror-image amounts cancelling out), hiding the real loan
                    // movement instead of reporting it -- and per the user's own point,
                    // the personal side must read as a non-event for personal tax, not as
                    // a second "business" line.
                    $businessSide = array_values($businessSides)[0];
                    $personalSide = ($businessSide['id'] === $a['id']) ? $b : $a;
                    $businessPaidOut = (float)$businessSide['amount'] < 0;
                    $categoryId = $businessPaidOut ? $loanRepaymentCatId : $loanReceivedCatId;
                    $type = $businessPaidOut ? 'LOAN_REPAYMENT' : 'LOAN_RECEIVED';
                    $updateLoanBusinessSide->execute([$personalSide['id'], $type, $categoryId, $businessSide['id']]);
                    $updateTransfer->execute([$businessSide['id'], $internalTransferCatId, $personalSide['id']]);
                } else {
                    // Generic transfer, or an ambiguous loan pair (0 or 2 business-flagged
                    // sides) -- still correctly excluded from P&L either way, just not
                    // directionally categorized.
                    $updateTransfer->execute([$b['id'], $internalTransferCatId, $a['id']]);
                    $updateTransfer->execute([$a['id'], $internalTransferCatId, $b['id']]);
                }
                $used[$i] = true; $used[$j] = true;
                $linked += 2;
                break;
            }
        }
        return $linked;
    }
}
