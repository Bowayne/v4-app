<?php
// AuditLogger utility for audit trail tracking

class AuditLogger {
    private $pdo;
    private $userId;

    public function __construct($pdo, $userId = null) {
        $this->pdo = $pdo;
        $this->userId = $userId;
    }

    /**
     * Log an action to the audit trail
     */
    public function log($action, $entityType, $entityId, $oldValues = null, $newValues = null, $description = '') {
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO audit_log (user_id, action, entity_type, entity_id, old_values, new_values, description, timestamp)
                VALUES (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values, :description, NOW())
            ");

            $stmt->execute([
                ':user_id' => $this->userId,
                ':action' => $action,
                ':entity_type' => $entityType,
                ':entity_id' => $entityId,
                ':old_values' => $oldValues ? json_encode($oldValues) : null,
                ':new_values' => $newValues ? json_encode($newValues) : null,
                // Every caller has always passed this; it was accepted and silently dropped
                // since the column never existed (confirmed 2026-08-09 while investigating
                // Cash Crusaders portal approvals -- the "via client portal by {staff}" text
                // was never actually persisted anywhere). $description defaults to '' not
                // null in the signature, but an empty string isn't meaningful to store either.
                ':description' => $description !== '' ? $description : null,
            ]);

            return true;
        } catch (Exception $e) {
            error_log("AuditLogger error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Log a CREATE action
     */
    public function logCreate($entityType, $entityId, $newValues) {
        return $this->log('CREATE', $entityType, $entityId, null, $newValues);
    }

    /**
     * Log an UPDATE action
     */
    public function logUpdate($entityType, $entityId, $oldValues, $newValues) {
        return $this->log('UPDATE', $entityType, $entityId, $oldValues, $newValues);
    }

    /**
     * Log a DELETE action (soft delete)
     */
    public function logDelete($entityType, $entityId, $oldValues) {
        return $this->log('DELETE', $entityType, $entityId, $oldValues, null);
    }

    /**
     * Log a STATUS_CHANGE action
     */
    public function logStatusChange($entityType, $entityId, $oldStatus, $newStatus, $reason = '') {
        $oldValues = ['status' => $oldStatus];
        $newValues = ['status' => $newStatus, 'reason' => $reason];
        return $this->log('STATUS_CHANGE', $entityType, $entityId, $oldValues, $newValues);
    }
}
