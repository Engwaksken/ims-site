<?php
declare(strict_types=1);

require_once __DIR__ . '/asset-request-description.php';
require_once __DIR__ . '/asset-location.php';
require_once __DIR__ . '/procurement-notify.php';

date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/asset-import.php';

/* ----------------------------------------------
   HELPERS
---------------------------------------------- */

function redirect_to_assets(): never
{
    // Procurement reviews asset requests too and sets where to go back to.
    header('Location: ' . ($GLOBALS['ims_asset_return'] ?? 'manage_assets'));
    exit;
}

function asset_flash(string $type, string $message): void
{
    $_SESSION[$type] = $message;
}

function asset_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d H:i:s');
}

/**
 * Resolve category from POST.
 * Prefers a numeric category_id; falls back to looking up by category name
 * (for Add/Edit forms that post the name string in `name="category"`).
 */
function resolveCategoryId(mysqli $conn): int
{
    $fromId = (int)($_POST['category_id'] ?? 0);
    if ($fromId > 0) {
        return categoryExists($conn, $fromId) ? $fromId : 0;
    }

    $name = trim((string)($_POST['category'] ?? ''));
    if ($name === '') {
        return 0;
    }

    $stmt = $conn->prepare("
        SELECT category_id
        FROM asset_categories
        WHERE category_name = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int)($row['category_id'] ?? 0);
}

function categoryExists(mysqli $conn, int $categoryId): bool
{
    $stmt = $conn->prepare("
        SELECT category_id
        FROM asset_categories
        WHERE category_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('i', $categoryId);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $exists;
}

/* ----------------------------------------------
   POST DISPATCHER
---------------------------------------------- */

function handleAssetPostActions(mysqli $conn, int $currentUserId, bool $isAssetManager): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $action = trim((string)($_POST['action'] ?? ''));

    try {
        match ($action) {
            'add_asset'            => addAsset($conn, $currentUserId, $isAssetManager),
            'import_assets'        => importAssets($conn, $currentUserId, $isAssetManager),
            'update_asset'         => updateAsset($conn, $isAssetManager),
            'delete_asset'         => deleteAsset($conn, $isAssetManager),
            'request_asset'        => requestAsset($conn, $currentUserId),
            'process_request'      => processAssetRequest($conn, $currentUserId, $isAssetManager),
            'delete_request'       => deleteAssetRequest($conn, $isAssetManager),
            'return_asset'         => returnAsset($conn, $isAssetManager),
            'update_depreciation'  => updateAssetDepreciation($conn, $isAssetManager),
            'offload_asset'        => offloadAsset($conn, $currentUserId, $isAssetManager),
            default                => null,
        };
    } catch (Throwable $e) {
        asset_flash('error', $e->getMessage());
        redirect_to_assets();
    }
}

/* ----------------------------------------------
   ADD ASSETS
---------------------------------------------- */

/** The code of another asset with this value in asset_code or serial_number, or null when it is free. */
function asset_taken_by(mysqli $conn, string $column, string $value, int $exceptId = 0): ?string
{
    if ($value === '') {
        return null;
    }
    $column = $column === 'serial_number' ? 'serial_number' : 'asset_code';
    $stmt = $conn->prepare("SELECT asset_code FROM assets WHERE LOWER(TRIM($column)) = LOWER(?) AND asset_id <> ? LIMIT 1");
    if (!$stmt) {
        throw new RuntimeException('The asset register could not be checked: ' . ims_db_error($conn->error));
    }
    $stmt->bind_param('si', $value, $exceptId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ? (string)$row['asset_code'] : null;
}

const ASSET_ADD_MAX = 50;

/** Put the posted assets back in the form, with what to correct. */
function asset_add_again(array $rows, string $message): never
{
    $_SESSION['asset_add_rows'] = $rows;
    asset_flash('error', $message);
    redirect_to_assets();
}

/** Save one or more assets from the Add Assets form. If one has a mistake, none is saved. */
function addAsset(mysqli $conn, int $currentUserId, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $fields = ['asset_code', 'asset_name', 'category_id', 'brand', 'model', 'serial_number', 'location', 'purchase_date', 'purchase_cost', 'condition_status', 'description'];
    $rows = [];
    foreach (is_array($_POST['items'] ?? null) ? $_POST['items'] : [] as $posted) {
        $row = [];
        foreach ($fields as $field) {
            $row[$field] = is_array($posted) && is_string($posted[$field] ?? null) ? trim($posted[$field]) : '';
        }
        // Leave out an extra entry that has nothing of its own.
        if ($row['asset_code'] . $row['asset_name'] . $row['serial_number'] . $row['description'] !== '') {
            $rows[] = $row;
        }
    }
    if (!$rows) {
        asset_flash('error', 'Enter at least one asset.');
        redirect_to_assets();
    }
    if (count($rows) > ASSET_ADD_MAX) {
        asset_add_again(array_slice($rows, 0, ASSET_ADD_MAX), 'You can add up to ' . ASSET_ADD_MAX . ' assets at a time. Use Import CSV for more.');
    }

    $valid = $problems = $seen = $seenSerials = [];
    foreach ($rows as $n => $row) {
        $wrong = [];
        $code = $row['asset_code'];
        $key = mb_strtolower($code, 'UTF-8');
        if ($code === '') {
            $wrong[] = 'the asset code is required';
        } elseif (mb_strlen($code) > 100) {
            $wrong[] = 'the asset code is too long';
        } elseif (isset($seen[$key])) {
            $wrong[] = "code $code is also used for asset {$seen[$key]}";
        } else {
            $seen[$key] = $n + 1;
            if (asset_taken_by($conn, 'asset_code', $code) !== null) {
                $wrong[] = "code $code already exists";
            }
        }
        $serial = asset_import_serial($row['serial_number']); // '' for "N/A" and the like
        if ($serial !== '') {
            $serialKey = mb_strtolower($serial, 'UTF-8');
            $owner = asset_taken_by($conn, 'serial_number', $serial);
            if (isset($seenSerials[$serialKey])) {
                $wrong[] = "serial number $serial is also used for asset {$seenSerials[$serialKey]}";
            } elseif ($owner !== null) {
                $wrong[] = "serial number $serial already belongs to asset $owner";
            }
            $seenSerials[$serialKey] ??= $n + 1;
        }
        if ($row['asset_name'] === '') {
            $wrong[] = 'the asset name is required';
        }
        if ((int)$row['category_id'] <= 0 || !categoryExists($conn, (int)$row['category_id'])) {
            $wrong[] = 'choose a category';
        }
        $date = $row['purchase_date'] !== '' ? asset_import_date($row['purchase_date']) : null;
        if ($row['purchase_date'] !== '' && $date === null) {
            $wrong[] = 'the purchase date is not valid';
        }
        $cost = $row['purchase_cost'] !== '' ? asset_import_cost($row['purchase_cost']) : 0.0;
        if ($cost === null || $cost < 0) {
            $wrong[] = 'the purchase cost is not a valid amount';
        }
        if ($wrong) {
            $problems[] = 'Asset ' . ($n + 1) . ': ' . implode(', ', $wrong) . '.';
            continue;
        }
        $valid[] = ['category_id' => (int)$row['category_id'], 'purchase_date' => $date, 'purchase_cost' => $cost,
            'condition_status' => in_array($row['condition_status'], ASSET_IMPORT_CONDITIONS, true) ? $row['condition_status'] : 'Good'] + $row;
    }
    if ($problems) {
        asset_add_again($rows, 'Nothing was saved. ' . implode(' ', $problems));
    }

    try {
        asset_import_save($conn, $valid, [], $currentUserId);
    } catch (Throwable $e) {
        asset_add_again($rows, 'Nothing was saved. ' . $e->getMessage());
    }

    asset_flash('success', count($valid) === 1 ? 'Asset added successfully.' : count($valid) . ' assets added successfully.');
    redirect_to_assets();
}

/* ----------------------------------------------
   UPDATE ASSET
---------------------------------------------- */

function updateAsset(mysqli $conn, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $asset_id         = (int)($_POST['asset_id']                ?? 0);
    $asset_code       = trim((string)($_POST['asset_code']       ?? ''));
    $asset_name       = trim((string)($_POST['asset_name']       ?? ''));
    $brand            = trim((string)($_POST['brand']            ?? ''));
    $model            = trim((string)($_POST['model']            ?? ''));
    $serial_number    = trim((string)($_POST['serial_number']    ?? ''));
    $purchase_date    = trim((string)($_POST['purchase_date']    ?? ''));
    $purchase_cost    = (float)($_POST['purchase_cost']          ?? 0);
    $condition_status = trim((string)($_POST['condition_status'] ?? 'Good'));
    $availability     = trim((string)($_POST['availability_status'] ?? 'Available'));
    $description      = trim((string)($_POST['description']      ?? ''));
    $category_id      = resolveCategoryId($conn);

    if ($asset_id <= 0) {
        asset_flash('error', 'Invalid asset selected.');
        redirect_to_assets();
    }

    $stmt = $conn->prepare('SELECT asset_code, serial_number FROM assets WHERE asset_id = ?');
    if (!$stmt) {
        throw new RuntimeException('The asset could not be read: ' . ims_db_error($conn->error));
    }
    $stmt->bind_param('i', $asset_id);
    $stmt->execute();
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$current) {
        asset_flash('error', 'That asset no longer exists.');
        redirect_to_assets();
    }

    // Open the form again with what was typed.
    $again = static function (string $message): never {
        $_SESSION['asset_edit_again'] = array_filter($_POST, 'is_string');
        unset($_SESSION['asset_edit_again']['csrf_token'], $_SESSION['asset_edit_again']['_token']);
        asset_flash('error', 'Not saved. ' . $message);
        redirect_to_assets();
    };

    if ($asset_code === '') {
        $again('Asset code is required.');
    }

    if ($asset_name === '') {
        $again('Asset name is required.');
    }

    if ($category_id <= 0) {
        $again('Please select a valid category.');
    }

    // Only when changed, so an asset that already shares a code or serial number can still be edited.
    $same = static fn(string $a, mixed $b): bool => mb_strtolower($a, 'UTF-8') === mb_strtolower(trim((string)$b), 'UTF-8');
    if (!$same($asset_code, $current['asset_code']) && asset_taken_by($conn, 'asset_code', $asset_code, $asset_id) !== null) {
        $again("Asset code $asset_code is already used by another asset.");
    }
    if (!$same($serial_number, $current['serial_number'])) {
        $owner = asset_taken_by($conn, 'serial_number', asset_import_serial($serial_number), $asset_id);
        if ($owner !== null) {
            $again("Serial number $serial_number already belongs to asset $owner.");
        }
    }

    if (!in_array($condition_status, ['New', 'Good', 'Fair', 'Damaged', 'Disposed'], true)) {
        $condition_status = 'Good';
    }

    if (!in_array($availability, ['Available', 'Assigned', 'Under Repair', 'Disposed'], true)) {
        $availability = 'Available';
    }

    $purchase_date = $purchase_date !== '' ? $purchase_date : null;

    /*
     * UPDATE
     * types: s s i s s s s d s s s s i
     *        asset_code asset_name category_id brand model serial_number
     *        purchase_date purchase_cost condition_status availability_status
     *        description updated_at asset_id
     * = ssissssdssssi  (13)
     */
    $stmt = $conn->prepare("
        UPDATE assets
        SET asset_code          = ?,
            asset_name          = ?,
            category_id         = ?,
            brand               = ?,
            model               = ?,
            serial_number       = ?,
            purchase_date       = ?,
            purchase_cost       = ?,
            condition_status    = ?,
            availability_status = ?,
            description         = ?,
            updated_at          = ?
        WHERE asset_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        asset_flash('error', 'Failed to prepare asset update: ' . ims_db_error($conn->error));
        redirect_to_assets();
    }

    $now = asset_now();

    $stmt->bind_param(
        'ssissssdssssi',
        $asset_code,
        $asset_name,
        $category_id,
        $brand,
        $model,
        $serial_number,
        $purchase_date,
        $purchase_cost,
        $condition_status,
        $availability,
        $description,
        $now,
        $asset_id
    );

    $ok  = $stmt->execute();
    $err = ims_db_error($stmt->error);
    $stmt->close();
    $note = $ok && isset($_POST['location']) ? asset_save_location($conn, $asset_id, (string)$_POST['location']) : '';

    asset_flash(
        $ok ? 'success' : 'error',
        $ok ? 'Asset updated successfully.' . $note : 'Failed to update asset: ' . $err
    );

    redirect_to_assets();
}

/* ----------------------------------------------
   DELETE ASSET
---------------------------------------------- */

function deleteAsset(mysqli $conn, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $asset_id = (int)($_POST['asset_id'] ?? 0);

    if ($asset_id <= 0) {
        asset_flash('error', 'Invalid asset selected.');
        redirect_to_assets();
    }

    $check = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM asset_assignments
        WHERE asset_id = ? AND status = 'Assigned'
    ");

    if ($check) {
        $check->bind_param('i', $asset_id);
        $check->execute();
        $row = $check->get_result()->fetch_assoc();
        $check->close();

        if ((int)($row['total'] ?? 0) > 0) {
            asset_flash('error', 'Cannot delete an asset while it is still assigned.');
            redirect_to_assets();
        }
    }

    $stmt = $conn->prepare("DELETE FROM assets WHERE asset_id = ? LIMIT 1");

    if (!$stmt) {
        asset_flash('error', 'Failed to prepare delete: ' . ims_db_error($conn->error));
        redirect_to_assets();
    }

    $stmt->bind_param('i', $asset_id);
    $ok  = $stmt->execute();
    $err = ims_db_error($stmt->error);
    $stmt->close();

    asset_flash(
        $ok ? 'success' : 'error',
        $ok ? 'Asset deleted successfully.' : 'Failed to delete asset: ' . $err
    );

    redirect_to_assets();
}

/* ----------------------------------------------
   REQUEST ASSET
---------------------------------------------- */

function requestAsset(mysqli $conn, int $currentUserId): never
{
    $asset_id       = (int)($_POST['asset_id']       ?? 0);
    $asset_name     = trim((string)($_POST['asset_name']     ?? ''));
    $category_id    = (int)($_POST['category_id']    ?? 0);
    $request_reason = trim((string)($_POST['request_reason'] ?? ''));
    $urgency_level  = trim((string)($_POST['urgency_level']  ?? 'Medium'));
    $description    = mb_substr(trim((string)($_POST['item_description'] ?? '')), 0, 5000);

    if (!in_array($urgency_level, ['Low', 'Medium', 'High'], true)) {
        $urgency_level = 'Medium';
    }

    if ($asset_name === '') {
        asset_flash('error', 'Asset name is required.');
        redirect_to_assets();
    }

    if ($category_id <= 0) {
        asset_flash('error', 'Please select a category.');
        redirect_to_assets();
    }

    if ($request_reason === '') {
        asset_flash('error', 'Request reason is required.');
        redirect_to_assets();
    }

    if (!categoryExists($conn, $category_id)) {
        asset_flash('error', 'Selected category does not exist.');
        redirect_to_assets();
    }

    $now       = asset_now();
    $assetIdDb = $asset_id > 0 ? $asset_id : null;

    if ($assetIdDb !== null) {
        $avail = $conn->prepare("SELECT availability_status FROM assets WHERE asset_id = ? LIMIT 1");
        if ($avail) {
            $avail->bind_param('i', $assetIdDb);
            $avail->execute();
            $availRow = $avail->get_result()->fetch_assoc();
            $avail->close();

            if (!$availRow || $availRow['availability_status'] !== 'Available') {
                asset_flash('error', 'The selected asset is no longer available.');
                redirect_to_assets();
            }
        }
    }

    /*
     * Two INSERT paths - keeps bind_param types clean when asset_id is NULL.
     *
     * With asset_id  ?  i i s i s s s s  (8) = 'iisissss'
     * Without        ?  i s i s s s s    (7) = 'isisssss'
     */
    if ($assetIdDb !== null) {
        $stmt = $conn->prepare("
            INSERT INTO asset_requests
                (staff_id, asset_id, asset_name, category_id, request_reason, urgency_level, status, requested_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, 'Pending', ?, ?)
        ");

        if (!$stmt) {
            asset_flash('error', 'Failed to prepare request: ' . ims_db_error($conn->error));
            redirect_to_assets();
        }

        $stmt->bind_param(
            'iisissss',
            $currentUserId,
            $assetIdDb,
            $asset_name,
            $category_id,
            $request_reason,
            $urgency_level,
            $now,
            $now
        );
    } else {
        $stmt = $conn->prepare("
            INSERT INTO asset_requests
                (staff_id, asset_name, category_id, request_reason, urgency_level, status, requested_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?)
        ");

        if (!$stmt) {
            asset_flash('error', 'Failed to prepare request: ' . ims_db_error($conn->error));
            redirect_to_assets();
        }

        $stmt->bind_param(
            'isissss',
            $currentUserId,
            $asset_name,
            $category_id,
            $request_reason,
            $urgency_level,
            $now,
            $now
        );
    }

    $ok  = $stmt->execute();
    $err = ims_db_error($stmt->error);
    $newRequestId = (int)$stmt->insert_id;
    $stmt->close();
    $descriptionNote = $ok ? asset_request_save_description($conn, $newRequestId, $currentUserId, $description) : '';
    if ($ok) {
        prn_submitted($conn, 'asset_request', $newRequestId, $asset_name, $currentUserId, $urgency_level);
    }

    asset_flash(
        $ok ? 'success' : 'error',
        $ok ? 'Asset request submitted successfully.' . $descriptionNote : 'Failed to submit request: ' . $err
    );

    redirect_to_assets();
}

/* ----------------------------------------------
   PROCESS REQUEST  (approve / reject)
---------------------------------------------- */

function processAssetRequest(mysqli $conn, int $currentUserId, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $request_id     = (int)($_POST['request_id']     ?? 0);
    $decision       = trim((string)($_POST['decision']       ?? ''));
    $asset_id       = (int)($_POST['asset_id']       ?? 0);
    $approval_notes = trim((string)($_POST['approval_notes'] ?? ''));

    if ($request_id <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
        asset_flash('error', 'Invalid request action.');
        redirect_to_assets();
    }

    if ($decision === 'Rejected' && $approval_notes === '') {
        asset_flash('error', 'Please enter a rejection reason.');
        redirect_to_assets();
    }

    $now = asset_now();

    $conn->begin_transaction();

    try {
        $stmt = $conn->prepare("
            SELECT request_id, staff_id, status, asset_name
            FROM asset_requests
            WHERE request_id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->bind_param('i', $request_id);
        $stmt->execute();
        $request = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$request) {
            throw new RuntimeException('Request not found.');
        }

        if ($request['status'] !== 'Pending') {
            throw new RuntimeException('This request has already been processed.');
        }

        /* -- REJECT -- */
        if ($decision === 'Rejected') {
            $stmt = $conn->prepare("
                UPDATE asset_requests
                SET status         = 'Rejected',
                    approved_by    = ?,
                    approval_notes = ?,
                    approved_at    = ?
                WHERE request_id = ?
                LIMIT 1
            ");
            $stmt->bind_param('issi', $currentUserId, $approval_notes, $now, $request_id);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
            prn_decided('asset_request', $request_id, (string)$request['asset_name'], (int)$request['staff_id'], $currentUserId, false, $approval_notes);
            asset_flash('success', 'Request rejected successfully.');
            redirect_to_assets();
        }

        /* -- APPROVE -- */
        if ($asset_id <= 0) {
            throw new RuntimeException('Please select an available asset to assign.');
        }

        $stmt = $conn->prepare("
            SELECT asset_id, availability_status
            FROM assets
            WHERE asset_id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->bind_param('i', $asset_id);
        $stmt->execute();
        $asset = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$asset) {
            throw new RuntimeException('Selected asset was not found.');
        }

        if ($asset['availability_status'] !== 'Available') {
            throw new RuntimeException('Selected asset is no longer available.');
        }

        /* Update request ? Issued */
        $stmt = $conn->prepare("
            UPDATE asset_requests
            SET asset_id       = ?,
                status         = 'Issued',
                approved_by    = ?,
                approval_notes = ?,
                approved_at    = ?
            WHERE request_id = ?
            LIMIT 1
        ");
        $stmt->bind_param('iissi', $asset_id, $currentUserId, $approval_notes, $now, $request_id);
        $stmt->execute();
        $stmt->close();

        /* Create assignment */
        $stmt = $conn->prepare("
            INSERT INTO asset_assignments
                (asset_id, staff_id, request_id, assigned_by, status, assigned_at)
            VALUES (?, ?, ?, ?, 'Assigned', ?)
        ");
        $stmt->bind_param('iiiis', $asset_id, $request['staff_id'], $request_id, $currentUserId, $now);
        $stmt->execute();
        $stmt->close();

        /* Mark asset Assigned */
        $stmt = $conn->prepare("
            UPDATE assets
            SET availability_status = 'Assigned',
                updated_at          = ?
            WHERE asset_id = ?
            LIMIT 1
        ");
        $stmt->bind_param('si', $now, $asset_id);
        $stmt->execute();
        $stmt->close();

        $conn->commit();
        prn_decided('asset_request', $request_id, (string)$request['asset_name'], (int)$request['staff_id'], $currentUserId, true, $approval_notes);
        asset_flash('success', 'Request approved and asset assigned successfully.');

    } catch (Throwable $e) {
        $conn->rollback();
        asset_flash('error', $e->getMessage());
    }

    redirect_to_assets();
}

/* ----------------------------------------------
   DELETE REQUEST
---------------------------------------------- */

function deleteAssetRequest(mysqli $conn, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $request_id = (int)($_POST['request_id'] ?? 0);

    if ($request_id <= 0) {
        asset_flash('error', 'Invalid request selected.');
        redirect_to_assets();
    }

    $check = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM asset_assignments
        WHERE request_id = ? AND status = 'Assigned'
    ");

    if ($check) {
        $check->bind_param('i', $request_id);
        $check->execute();
        $row = $check->get_result()->fetch_assoc();
        $check->close();

        if ((int)($row['total'] ?? 0) > 0) {
            asset_flash('error', 'Cannot delete a request with an active assigned asset.');
            redirect_to_assets();
        }
    }

    $stmt = $conn->prepare("DELETE FROM asset_requests WHERE request_id = ? LIMIT 1");

    if (!$stmt) {
        asset_flash('error', 'Failed to prepare delete: ' . ims_db_error($conn->error));
        redirect_to_assets();
    }

    $stmt->bind_param('i', $request_id);
    $ok  = $stmt->execute();
    $err = ims_db_error($stmt->error);
    $stmt->close();

    asset_flash(
        $ok ? 'success' : 'error',
        $ok ? 'Request deleted successfully.' : 'Failed to delete request: ' . $err
    );

    redirect_to_assets();
}

/* ----------------------------------------------
   RETURN ASSET
---------------------------------------------- */

function returnAsset(mysqli $conn, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $assignment_id = (int)($_POST['assignment_id'] ?? 0);
    $return_notes  = trim((string)($_POST['return_notes'] ?? ''));

    if ($assignment_id <= 0) {
        asset_flash('error', 'Invalid assignment selected.');
        redirect_to_assets();
    }

    $now = asset_now();

    $conn->begin_transaction();

    try {
        $stmt = $conn->prepare("
            SELECT asset_id, request_id
            FROM asset_assignments
            WHERE assignment_id = ? AND status = 'Assigned'
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->bind_param('i', $assignment_id);
        $stmt->execute();
        $assignment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$assignment) {
            throw new RuntimeException('Assignment not found or already returned.');
        }

        $stmt = $conn->prepare("
            UPDATE asset_assignments
            SET status       = 'Returned',
                returned_at  = ?,
                return_notes = ?
            WHERE assignment_id = ?
            LIMIT 1
        ");
        $stmt->bind_param('ssi', $now, $return_notes, $assignment_id);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("
            UPDATE assets
            SET availability_status = 'Available',
                updated_at          = ?
            WHERE asset_id = ?
            LIMIT 1
        ");
        $stmt->bind_param('si', $now, $assignment['asset_id']);
        $stmt->execute();
        $stmt->close();

        if (!empty($assignment['request_id'])) {
            $stmt = $conn->prepare("
                UPDATE asset_requests
                SET status = 'Returned'
                WHERE request_id = ?
                LIMIT 1
            ");
            $stmt->bind_param('i', $assignment['request_id']);
            $stmt->execute();
            $stmt->close();
        }

        $conn->commit();
        asset_flash('success', 'Asset returned successfully.');

    } catch (Throwable $e) {
        $conn->rollback();
        asset_flash('error', $e->getMessage());
    }

    redirect_to_assets();
}

/* ----------------------------------------------
   UPDATE DEPRECIATION
---------------------------------------------- */

function updateAssetDepreciation(mysqli $conn, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $asset_id = (int)($_POST['asset_id']          ?? 0);
    $rate     = (float)($_POST['depreciation_rate'] ?? 0);

    if ($asset_id <= 0 || $rate < 0 || $rate > 100) {
        asset_flash('error', 'Invalid depreciation details. Rate must be between 0 and 100.');
        redirect_to_assets();
    }

    $stmt = $conn->prepare("
        SELECT purchase_cost
        FROM assets
        WHERE asset_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        asset_flash('error', 'Database error: ' . ims_db_error($conn->error));
        redirect_to_assets();
    }

    $stmt->bind_param('i', $asset_id);
    $stmt->execute();
    $asset = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$asset) {
        asset_flash('error', 'Asset not found.');
        redirect_to_assets();
    }

    $purchaseCost = (float)$asset['purchase_cost'];
    $currentValue = max(0.0, $purchaseCost - (($purchaseCost * $rate) / 100));
    $now          = asset_now();

    $stmt = $conn->prepare("
        UPDATE assets
        SET depreciation_rate = ?,
            current_value     = ?,
            updated_at        = ?
        WHERE asset_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        asset_flash('error', 'Failed to prepare depreciation update: ' . ims_db_error($conn->error));
        redirect_to_assets();
    }

    $stmt->bind_param('ddsi', $rate, $currentValue, $now, $asset_id);
    $ok  = $stmt->execute();
    $err = ims_db_error($stmt->error);
    $stmt->close();

    asset_flash(
        $ok ? 'success' : 'error',
        $ok ? 'Depreciation updated successfully.' : 'Failed to update depreciation: ' . $err
    );

    redirect_to_assets();
}

/* ----------------------------------------------
   OFFLOAD ASSET
---------------------------------------------- */

function offloadAsset(mysqli $conn, int $currentUserId, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $asset_id = (int)($_POST['asset_id']      ?? 0);
    $reason   = trim((string)($_POST['offload_reason'] ?? ''));

    if ($asset_id <= 0) {
        asset_flash('error', 'Invalid asset selected.');
        redirect_to_assets();
    }

    if ($reason === '') {
        asset_flash('error', 'Offload reason is required.');
        redirect_to_assets();
    }

    /* Block offload while still assigned */
    $check = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM asset_assignments
        WHERE asset_id = ? AND status = 'Assigned'
    ");

    if ($check) {
        $check->bind_param('i', $asset_id);
        $check->execute();
        $row = $check->get_result()->fetch_assoc();
        $check->close();

        if ((int)($row['total'] ?? 0) > 0) {
            asset_flash('error', 'Cannot offload an asset that is currently assigned.');
            redirect_to_assets();
        }
    }

    $now = asset_now();

    $stmt = $conn->prepare("
        UPDATE assets
        SET availability_status = 'Disposed',
            condition_status    = 'Disposed',
            offload_status      = 'Offloaded',
            offload_reason      = ?,
            offloaded_by        = ?,
            offloaded_at        = ?,
            updated_at          = ?
        WHERE asset_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        asset_flash('error', 'Failed to prepare offload: ' . ims_db_error($conn->error));
        redirect_to_assets();
    }

    $stmt->bind_param('sissi', $reason, $currentUserId, $now, $now, $asset_id);
    $ok  = $stmt->execute();
    $err = ims_db_error($stmt->error);
    $stmt->close();

    asset_flash(
        $ok ? 'success' : 'error',
        $ok ? 'Asset offloaded successfully.' : 'Failed to offload asset: ' . $err
    );

    redirect_to_assets();
}

/* ----------------------------------------------
   DATA FETCHERS
---------------------------------------------- */

function getManageAssetsData(mysqli $conn, int $currentUserId, bool $isAssetManager): array
{
    return [
        'stats'            => getAssetStats($conn),
        'categories'       => getAssetCategories($conn),
        'assets'           => getAssets($conn),
        'requests'         => getAssetRequests($conn, $currentUserId, $isAssetManager),
        'assignments'      => getAssetAssignments($conn, $currentUserId, $isAssetManager),
        'available_assets' => getAvailableAssets($conn),
    ];
}

function getAssetStats(mysqli $conn): array
{
    $stats = [
        'total_assets'     => 0,
        'available_assets' => 0,
        'assigned_assets'  => 0,
        'pending_requests' => 0,
    ];

    $res = $conn->query("
        SELECT
            COUNT(*) AS total_assets,
            COALESCE(SUM(CASE WHEN availability_status = 'Available' THEN 1 ELSE 0 END), 0) AS available_assets,
            COALESCE(SUM(CASE WHEN availability_status = 'Assigned'  THEN 1 ELSE 0 END), 0) AS assigned_assets
        FROM assets
    ");

    if ($res) {
        $row                       = $res->fetch_assoc();
        $stats['total_assets']     = (int)($row['total_assets']     ?? 0);
        $stats['available_assets'] = (int)($row['available_assets'] ?? 0);
        $stats['assigned_assets']  = (int)($row['assigned_assets']  ?? 0);
    }

    $res = $conn->query("SELECT COUNT(*) AS total FROM asset_requests WHERE status = 'Pending'");
    if ($res) {
        $stats['pending_requests'] = (int)($res->fetch_assoc()['total'] ?? 0);
    }

    return $stats;
}

function getAssetCategories(mysqli $conn): array
{
    $rows = [];

    $res = $conn->query("
        SELECT category_id, category_name, description
        FROM asset_categories
        ORDER BY category_name ASC
    ");

    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    return $rows;
}

function getAssets(mysqli $conn): array
{
    $rows = [];

    $res = $conn->query("
        SELECT
            a.*,
            c.category_name,
            u.full_name AS creator_name
        FROM assets a
        LEFT JOIN asset_categories c ON c.category_id = a.category_id
        LEFT JOIN users u            ON u.user_id      = a.created_by
        ORDER BY a.asset_id DESC
    ");

    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    return $rows;
}

function getAssetRequests(mysqli $conn, int $currentUserId, bool $isAssetManager): array
{
    $rows = [];

    if ($isAssetManager) {
        $res = $conn->query("
            SELECT
                ar.*,
                u.full_name      AS staff_name,
                c.category_name,
                a.asset_code,
                a.asset_name     AS assigned_asset
            FROM asset_requests ar
            JOIN  users u                ON u.user_id      = ar.staff_id
            LEFT JOIN asset_categories c ON c.category_id  = ar.category_id
            LEFT JOIN assets a           ON a.asset_id     = ar.asset_id
            ORDER BY ar.requested_at DESC
        ");

        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    $stmt = $conn->prepare("
        SELECT
            ar.*,
            u.full_name      AS staff_name,
            c.category_name,
            a.asset_code,
            a.asset_name     AS assigned_asset
        FROM asset_requests ar
        JOIN  users u                ON u.user_id      = ar.staff_id
        LEFT JOIN asset_categories c ON c.category_id  = ar.category_id
        LEFT JOIN assets a           ON a.asset_id     = ar.asset_id
        WHERE ar.staff_id = ?
        ORDER BY ar.requested_at DESC
    ");

    if ($stmt) {
        $stmt->bind_param('i', $currentUserId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
    }

    return $rows;
}

function getAssetAssignments(mysqli $conn, int $currentUserId, bool $isAssetManager): array
{
    $rows = [];

    if ($isAssetManager) {
        $res = $conn->query("
            SELECT
                aa.*,
                a.asset_code,
                a.asset_name,
                c.category_name,
                u.full_name      AS staff_name,
                ub.full_name     AS assigned_by_name
            FROM asset_assignments aa
            JOIN  assets a               ON a.asset_id     = aa.asset_id
            LEFT JOIN asset_categories c ON c.category_id  = a.category_id
            JOIN  users u                ON u.user_id      = aa.staff_id
            LEFT JOIN users ub           ON ub.user_id     = aa.assigned_by
            ORDER BY aa.assignment_id DESC
        ");

        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    $stmt = $conn->prepare("
        SELECT
            aa.*,
            a.asset_code,
            a.asset_name,
            c.category_name,
            u.full_name      AS staff_name,
            ub.full_name     AS assigned_by_name
        FROM asset_assignments aa
        JOIN  assets a               ON a.asset_id     = aa.asset_id
        LEFT JOIN asset_categories c ON c.category_id  = a.category_id
        JOIN  users u                ON u.user_id      = aa.staff_id
        LEFT JOIN users ub           ON ub.user_id     = aa.assigned_by
        WHERE aa.staff_id = ?
        ORDER BY aa.assignment_id DESC
    ");

    if ($stmt) {
        $stmt->bind_param('i', $currentUserId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
    }

    return $rows;
}

function getAvailableAssets(mysqli $conn): array
{
    $rows = [];

    $res = $conn->query("
        SELECT
            a.asset_id,
            a.asset_code,
            a.asset_name,
            a.category_id,
            c.category_name
        FROM assets a
        LEFT JOIN asset_categories c ON c.category_id = a.category_id
        WHERE a.availability_status = 'Available'
        ORDER BY a.asset_name ASC
    ");

    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    return $rows;
}