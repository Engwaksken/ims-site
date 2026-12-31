<?php
declare(strict_types=1);

/*
 * Where an asset is kept (assets.location), and which assets should have a
 * serial number. Used by Manage Assets, the CSV import and the annual audit.
 */

/** True when the column exists; adds it the first time if the migration has not run. */
function asset_location_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $col = $conn->query("SHOW COLUMNS FROM assets LIKE 'location'");
        $ready = ($col && $col->num_rows > 0)
            || (bool)$conn->query('ALTER TABLE assets ADD COLUMN location VARCHAR(150) NULL');
        if (!$ready) {
            error_log('assets.location: ' . $conn->error);
        }
    } catch (Throwable $e) {
        error_log('assets.location: ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

/** Store where an asset is kept. Returns '' or a sentence to add to the message when it could not be stored. */
function asset_save_location(mysqli $conn, int $assetId, string $location): string
{
    $location = mb_substr(trim($location), 0, 150);
    if (asset_location_ready($conn)) {
        $value = $location !== '' ? $location : null;
        $stmt = $conn->prepare('UPDATE assets SET location = ? WHERE asset_id = ?');
        if ($stmt) {
            $stmt->bind_param('si', $value, $assetId);
            $ok = $stmt->execute();
            if (!$ok) {
                error_log('asset_save_location: ' . $stmt->error);
            }
            $stmt->close();
            if ($ok) {
                return '';
            }
        }
    }

    return $location === '' ? '' : ' The location could not be saved.';
}

/** Locations already in use, to suggest while typing. */
function asset_known_locations(mysqli $conn): array
{
    if (!asset_location_ready($conn)) {
        return [];
    }
    $res = $conn->query("SELECT DISTINCT location FROM assets WHERE location IS NOT NULL AND location <> '' ORDER BY location LIMIT 300");

    return $res ? array_column($res->fetch_all(MYSQLI_ASSOC), 'location') : [];
}

/** Laptops, tablets, phones and similar devices should have a serial number. */
function asset_needs_serial(?string $category, ?string $name): bool
{
    return (bool)preg_match(
        '/\b(laptop|notebook pc|macbook|chromebook|tablet|ipad|phone|smartphone|iphone|computer|desktop|monitor|printer|scanner|projector|router|camera|server|television|tv)s?\b/i',
        $category . ' ' . $name
    );
}
