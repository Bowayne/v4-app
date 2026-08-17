<?php
require_once __DIR__ . '/../config/smtp.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/AuditLogger.php';

// Converts an expired price_list_bookings hold into a real job. There's no cron on this
// shared-hosting tier, so this runs opportunistically -- called from both the client portal
// (PortalController::listBookings/listJobs) and the staff job list (JobsController::list) --
// whichever side happens to load first after the 1-hour hold passes is the one that converts it.
class BookingConverter {
    public static function convertDue($pdo) {
        $due = $pdo->query("SELECT * FROM price_list_bookings WHERE status = 'pending' AND convert_at <= NOW()")
            ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($due as $booking) {
            self::convertOne($pdo, $booking);
        }
    }

    private static function convertOne($pdo, $booking) {
        $jobNumber = self::generateJobNumber($pdo);
        $intakeNotes = 'Auto-booked via client portal Pricing and Bookings: ' . $booking['item_type']
            . ($booking['price_min'] !== null ? sprintf(' (estimated R%s - R%s)', $booking['price_min'], $booking['price_max']) : '')
            . '. Awaiting free collection from customer.';

        $stmt = $pdo->prepare("
            INSERT INTO jobs (job_number, stock_code, customer_id, status, intake_date, intake_notes)
            VALUES (?, ?, ?, 'pending_collection', CURDATE(), ?)
        ");
        $stmt->execute([$jobNumber, $booking['stock_code'], $booking['customer_id'], $intakeNotes]);
        $jobId = $pdo->lastInsertId();

        $pdo->prepare("UPDATE price_list_bookings SET status = 'converted', job_id = ? WHERE id = ?")
            ->execute([$jobId, $booking['id']]);

        $audit = new AuditLogger($pdo, null);
        $audit->log('CREATE', 'Job', $jobId, null, ['job_number' => $jobNumber, 'status' => 'pending_collection'],
            "Job auto-created from expired price-list booking #{$booking['id']} ({$booking['item_type']}, stock code {$booking['stock_code']})");

        self::notifyStaff($pdo, $booking, $jobNumber);
    }

    // Safe MAX-based sequence (unlike JobsController::generateJobNumber()'s COUNT(*)+1, which
    // can collide after a gap -- see feedback_v4_checklist_number_generator.md for the same
    // bug class on checklist numbers). Only used for auto-converted bookings.
    private static function generateJobNumber($pdo) {
        $stmt = $pdo->query("
            SELECT job_number FROM jobs WHERE job_number LIKE 'JB-%'
            ORDER BY CAST(SUBSTRING(job_number, 4) AS UNSIGNED) DESC LIMIT 1
        ");
        $last = $stmt->fetch(PDO::FETCH_ASSOC);
        $nextNum = $last ? ((int)substr($last['job_number'], 3) + 1) : 1;
        return 'JB-' . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
    }

    private static function notifyStaff($pdo, $booking, $jobNumber) {
        $stmt = $pdo->prepare("SELECT email FROM users WHERE role = 'administrator' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute();
        $adminEmail = $stmt->fetch(PDO::FETCH_ASSOC)['email'] ?? null;
        if (!$adminEmail) return;

        $custStmt = $pdo->prepare("SELECT name FROM customers WHERE id = ?");
        $custStmt->execute([$booking['customer_id']]);
        $customerName = $custStmt->fetch(PDO::FETCH_ASSOC)['name'] ?? 'Customer';

        $subject = "New free-collection booking: Job {$jobNumber} ({$customerName})";
        $htmlBody = "<div style='font-family:Arial,sans-serif;color:#222;'>"
            . "<p><strong>" . htmlspecialchars($customerName) . "</strong> booked a device in via Pricing and Bookings, and the 1-hour hold has now expired.</p>"
            . "<p>Item type: <strong>" . htmlspecialchars($booking['item_type']) . "</strong><br>Stock code: <strong>" . htmlspecialchars($booking['stock_code']) . "</strong></p>"
            . "<p>Job <strong>{$jobNumber}</strong> was created with status <em>Pending Free Collection</em> -- arrange pickup and complete intake.</p></div>";
        $textBody = "{$customerName} booked a device in via Pricing and Bookings. Job {$jobNumber} created, status Pending Free Collection. "
            . "Item: {$booking['item_type']}, stock code {$booking['stock_code']}.";

        $mailer = new Mailer();
        $mailer->send([$adminEmail], $subject, $htmlBody, $textBody);
    }
}
