<?php
require_once __DIR__ . '/OneDriveClient.php';

// Keeps a customer's OneDrive folder (and, when their own name changes, their files' names too)
// matching our owner/branch structure: root -> customer name for a standalone/owner customer,
// or root -> owner's folder -> branch's short name for a branch. The short name strips whatever
// leading underscore-separated words every branch under that owner shares (e.g.
// "Cash_Crusaders_Heidedal" -> "Heidedal" when its siblings are Cash_Crusaders_Maseru etc) --
// see branchShortName().
//
// Never eagerly creates a folder for a customer who's never had anything uploaded -- resolveFolder()
// is the only thing that creates one, called lazily from DocumentsController::upload(). Everything
// else here (syncAfterCustomerChange) only ever moves/renames a folder that already exists.
class OneDriveFolderSync {
    private $pdo;
    private $onedrive;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->onedrive = new OneDriveClient($pdo);
    }

    // Get-or-create. Used by DocumentsController::upload() on a customer/branch's first import.
    public function resolveFolder($customerId) {
        $customer = $this->fetchCustomer($customerId);
        if (!$customer) throw new Exception('Customer not found');
        if ($customer['onedrive_folder_item_id']) return $customer['onedrive_folder_item_id'];

        [$parentId, $name] = $this->desiredLocation($customer);
        $folderId = $this->onedrive->ensureFolder($parentId, $name);
        $this->pdo->prepare("UPDATE customers SET onedrive_folder_item_id = ? WHERE id = ?")->execute([$folderId, $customer['id']]);
        return $folderId;
    }

    // Call once, after a customer update has already been committed, whenever that update
    // touched `name` or `owner_customer_id`. $previousOwnerId/$previousName are that customer's
    // values *before* the update (only pass the ones that actually changed; null = unchanged) --
    // needed to (a) also resync the sibling branches it just left, whose shared short-name prefix
    // may now be different, and (b) rename this customer's own already-uploaded files if their
    // name changed. Never throws -- a OneDrive hiccup here shouldn't fail the customer save;
    // errors are swallowed and the affected folder/file just stays stale until the next edit or
    // upload retries it.
    public function syncAfterCustomerChange($customerId, $previousOwnerId = null, $previousName = null) {
        try {
            $customer = $this->fetchCustomer($customerId);
            if (!$customer) return;

            $toResyncFolders = [$customerId];
            $newOwnerId = $customer['owner_customer_id'] ? (int)$customer['owner_customer_id'] : null;
            if ($previousOwnerId && (int)$previousOwnerId !== $newOwnerId) {
                foreach ($this->branchIds($previousOwnerId) as $id) $toResyncFolders[] = $id;
            }
            if ($newOwnerId) {
                foreach ($this->branchIds($newOwnerId) as $id) $toResyncFolders[] = $id;
            }
            foreach (array_unique($toResyncFolders) as $id) {
                $this->syncFolder($id);
            }

            if ($previousName !== null && $previousName !== $customer['name']) {
                $this->renameCustomerFiles($customerId, $previousName, $customer['name']);
            }
        } catch (Exception $e) {
            // Best-effort -- see doc comment above.
        }
    }

    private function syncFolder($customerId) {
        $customer = $this->fetchCustomer($customerId);
        // No cached folder = nothing has ever been uploaded for them -- leave it for
        // resolveFolder() to create correctly, whenever that first happens.
        if (!$customer || !$customer['onedrive_folder_item_id']) return;

        [$parentId, $name] = $this->desiredLocation($customer);

        try {
            $current = $this->onedrive->getItemLocation($customer['onedrive_folder_item_id']);
        } catch (Exception $e) {
            return;
        }

        if ($current['parentId'] !== $parentId || $current['name'] !== $name) {
            $this->onedrive->moveAndRename($customer['onedrive_folder_item_id'], $parentId, $name);
        }
    }

    // Renames every one of this customer's own already-uploaded files to swap the old name
    // component for the new one (e.g. "1813_Cash_Crusaders_Heidedal_001.jpg" ->
    // "1813_Cash_Crusaders_Fichardtpark_001.jpg"). One Graph call per file; a single file's
    // failure doesn't stop the rest.
    private function renameCustomerFiles($customerId, $oldName, $newName) {
        $stmt = $this->pdo->prepare("SELECT id, onedrive_item_id, stored_filename FROM documents WHERE customer_id = ? AND deleted_at IS NULL");
        $stmt->execute([$customerId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $doc) {
            $newFilename = str_replace($oldName, $newName, $doc['stored_filename']);
            if ($newFilename === $doc['stored_filename']) continue;
            try {
                $this->onedrive->renameItem($doc['onedrive_item_id'], $newFilename);
                $this->pdo->prepare("UPDATE documents SET stored_filename = ? WHERE id = ?")->execute([$newFilename, $doc['id']]);
            } catch (Exception $e) {
                // Leave this one's DB record/OneDrive name mismatched rather than abort the batch.
            }
        }
    }

    private function desiredLocation($customer) {
        if ($customer['owner_customer_id']) {
            $ownerFolderId = $this->resolveFolder($customer['owner_customer_id']);
            return [$ownerFolderId, $this->branchShortName($customer)];
        }
        $auth = $this->pdo->query("SELECT root_folder_item_id FROM onedrive_auth WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if (!$auth || !$auth['root_folder_item_id']) {
            throw new Exception('OneDrive is not connected yet -- an admin needs to connect it from Settings');
        }
        return [$auth['root_folder_item_id'], $customer['name']];
    }

    // e.g. "Cash_Crusaders_Heidedal" -> "Heidedal": strips whatever leading underscore-separated
    // words are shared by every branch under the same owner. Falls back to the full name if
    // there's only one branch, or the branches don't actually share a common prefix.
    private function branchShortName($customer) {
        $siblingNames = $this->branchNames($customer['owner_customer_id']);
        if (count($siblingNames) <= 1) return $customer['name'];

        $wordLists = array_map(fn($n) => explode('_', $n), $siblingNames);
        $minLen = min(array_map('count', $wordLists));
        $commonLen = 0;
        for ($i = 0; $i < $minLen; $i++) {
            $word = $wordLists[0][$i];
            foreach ($wordLists as $words) {
                if ($words[$i] !== $word) break 2;
            }
            $commonLen++;
        }
        if ($commonLen === 0 || $commonLen >= $minLen) return $customer['name'];

        return implode('_', array_slice(explode('_', $customer['name']), $commonLen));
    }

    private function fetchCustomer($customerId) {
        $stmt = $this->pdo->prepare("SELECT id, name, owner_customer_id, onedrive_folder_item_id FROM customers WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function branchIds($ownerId) {
        $stmt = $this->pdo->prepare("SELECT id FROM customers WHERE owner_customer_id = ? AND deleted_at IS NULL");
        $stmt->execute([$ownerId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function branchNames($ownerId) {
        $stmt = $this->pdo->prepare("SELECT name FROM customers WHERE owner_customer_id = ? AND deleted_at IS NULL");
        $stmt->execute([$ownerId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
?>
