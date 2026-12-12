<?php
declare(strict_types=1);

/*
 * Optional "Item description" on asset requests (asset_requests.item_description).
 * Used by Procurement (process_my_requests.php) and Assets (manage-assets.php).
 */

/** True when the column exists; adds it the first time if the migration has not run. */
function asset_request_description_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $col = $conn->query("SHOW COLUMNS FROM asset_requests LIKE 'item_description'");
        $ready = ($col && $col->num_rows > 0)
            || (bool)$conn->query('ALTER TABLE asset_requests ADD COLUMN item_description TEXT NULL AFTER asset_name');
    } catch (Throwable $e) {
        error_log('asset_requests.item_description: ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

/**
 * Store the description on a request just saved. Returns '' or a sentence to
 * add to the message when it could not be stored.
 */
function asset_request_save_description(mysqli $conn, int $requestId, int $staffId, string $description): string
{
    try {
        if (asset_request_description_ready($conn)) {
            $value = $description !== '' ? $description : null;
            $stmt = $conn->prepare('UPDATE asset_requests SET item_description = ? WHERE request_id = ? AND staff_id = ?');
            if ($stmt) {
                $stmt->bind_param('sii', $value, $requestId, $staffId);
                $ok = $stmt->execute();
                $stmt->close();
                if ($ok) {
                    return '';
                }
            }
        }
    } catch (Throwable $e) {
        error_log('asset_request_save_description: ' . $e->getMessage());
    }

    return $description === '' ? '' : ' The item description could not be saved.';
}
