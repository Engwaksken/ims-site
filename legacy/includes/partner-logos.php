<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Partners of projects and programs, and their logos on PDF reports
|--------------------------------------------------------------------------
| A partner (partners table) has one logo. Each project / program lists the
| partners it works with (project_partners / program_partners) and, per
| partner, where its logo goes on the PDFs generated for that project or
| program: application exports, event reports and attendance lists, and
| applicants-vs-attendance. The organisation logo stays top left
| (ims_brand_pdf in pdf-branding.php); partner logos are drawn beside it,
| top right or along the bottom, in the order set.
|
| Logos are stored in public/uploads/partner-logos/<32 hex>.<ext> and
| served by partner-logo.php (logos are public by nature).
*/

if (!function_exists('pl_ensure_schema')) {

    /** Add the columns this feature needs (migration 2026_12_19_partner_logos.sql). */
    function pl_ensure_schema(mysqli $conn): bool
    {
        static $done = null;
        if ($done !== null) {
            return $done;
        }
        $columns = [
            ['partners', 'logo', 'VARCHAR(255) NULL'],
            ['project_partners', 'pdf_position', 'VARCHAR(20) NULL'],
            ['project_partners', 'sort_order', 'INT NOT NULL DEFAULT 0'],
            ['program_partners', 'pdf_position', 'VARCHAR(20) NULL'],
            ['program_partners', 'sort_order', 'INT NOT NULL DEFAULT 0'],
        ];
        $done = true;
        foreach ($columns as [$table, $column, $definition]) {
            if (pl_has_column($conn, $table, $column)) {
                continue;
            }
            try {
                $conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            } catch (Throwable $e) {
                error_log("partner-logos: could not add {$table}.{$column}: " . $e->getMessage());
            }
            if (!pl_has_column($conn, $table, $column, true)) {
                $done = false;
            }
        }
        return $done;
    }

    function pl_has_column(mysqli $conn, string $table, string $column, bool $refresh = false): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if ($refresh || !array_key_exists($key, $cache)) {
            try {
                $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '" . $conn->real_escape_string($column) . "'");
                $cache[$key] = $res instanceof mysqli_result && $res->num_rows > 0;
            } catch (Throwable $e) {
                $cache[$key] = false;
            }
        }
        return $cache[$key];
    }

    /** Where a partner logo can go on generated PDFs, keyed as stored. */
    function pl_positions(): array
    {
        return [
            'header_right'  => 'Top right',
            'header_left'   => 'Top left, beside our logo',
            'footer_left'   => 'Bottom left',
            'footer_center' => 'Bottom centre',
            'footer_right'  => 'Bottom right',
            'hidden'        => 'Not on PDFs',
        ];
    }

    function pl_clean_position(?string $position): string
    {
        $position = (string)$position;
        return array_key_exists($position, pl_positions()) ? $position : 'header_right';
    }

    /** [table, id column] for 'project' or 'program'. */
    function pl_link_table(string $kind): array
    {
        return $kind === 'program' ? ['program_partners', 'program_id'] : ['project_partners', 'project_id'];
    }

    function pl_logo_dir(): string
    {
        return dirname(__DIR__, 2) . '/public/uploads/partner-logos';
    }

    /** File name part of a stored logo value, or '' when it is not one of ours. */
    function pl_logo_name(?string $stored): string
    {
        return preg_match('#(?:^|/)([a-f0-9]{32}\.(?:png|jpe?g|webp))$#i', trim((string)$stored), $m) ? $m[1] : '';
    }

    /** Absolute path of a stored logo, or null when missing. */
    function pl_logo_file(?string $stored): ?string
    {
        $name = pl_logo_name($stored);
        if ($name === '') {
            return null;
        }
        $path = pl_logo_dir() . '/' . $name;
        return is_file($path) ? $path : null;
    }

    function pl_logo_url(?string $stored): string
    {
        $name = pl_logo_name($stored);
        return $name === '' ? '' : 'partner-logo?file=' . rawurlencode($name);
    }

    /**
     * Store an uploaded logo; returns the value to save in partners.logo.
     * Throws InvalidArgumentException with a message for the user.
     */
    function pl_store_logo(array $file): string
    {
        if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            throw new InvalidArgumentException('The partner logo could not be uploaded.');
        }
        if ((int)($file['size'] ?? 0) > 3 * 1024 * 1024) {
            throw new InvalidArgumentException('Partner logos must be 3 MB or smaller.');
        }
        $image = @getimagesize((string)$file['tmp_name']);
        $mime = is_array($image) ? (string)($image['mime'] ?? '') : '';
        $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        if (!isset($allowed[$mime]) || empty($image[0]) || empty($image[1]) || $image[0] > 5000 || $image[1] > 5000) {
            throw new InvalidArgumentException('Partner logos must be a PNG, JPEG or WebP image.');
        }
        $dir = pl_logo_dir();
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new InvalidArgumentException('Could not create the partner logo folder.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $name)) {
            throw new InvalidArgumentException('Could not store the partner logo.');
        }
        @chmod($dir . '/' . $name, 0644);
        return 'uploads/partner-logos/' . $name;
    }

    function pl_remove_logo(?string $stored): void
    {
        $path = pl_logo_file($stored);
        if ($path !== null) {
            @unlink($path);
        }
    }

    /** One file from $_FILES['x'] or from a multi-file field $_FILES['x'][..][$index]. */
    function pl_uploaded(array $files, string $field, $index = null): ?array
    {
        $f = $files[$field] ?? null;
        if (!is_array($f)) {
            return null;
        }
        if ($index !== null) {
            if (!is_array($f['error'] ?? null) || !isset($f['error'][$index])) {
                return null;
            }
            $f = [
                'name' => $f['name'][$index] ?? '', 'type' => $f['type'][$index] ?? '',
                'tmp_name' => $f['tmp_name'][$index] ?? '', 'error' => $f['error'][$index], 'size' => $f['size'][$index] ?? 0,
            ];
        }
        return (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? null : $f;
    }

    /** Replace a partner's logo with an uploaded one (old file removed). */
    function pl_set_partner_logo(mysqli $conn, int $partnerId, array $file): void
    {
        pl_ensure_schema($conn);
        $old = $conn->query('SELECT logo FROM partners WHERE partner_id = ' . $partnerId)->fetch_assoc()['logo'] ?? null;
        $stored = pl_store_logo($file);
        $stmt = $conn->prepare('UPDATE partners SET logo = ? WHERE partner_id = ?');
        $stmt->bind_param('si', $stored, $partnerId);
        $stmt->execute();
        $stmt->close();
        if ($old && $old !== $stored) {
            pl_remove_logo($old);
        }
    }

    /** Every partner, for the picker: partner_id, partner_name, logo. */
    function pl_all_partners(mysqli $conn): array
    {
        pl_ensure_schema($conn);
        $logo = pl_has_column($conn, 'partners', 'logo') ? 'logo' : 'NULL AS logo';
        $res = $conn->query("SELECT partner_id, partner_name, partner_type, {$logo} FROM partners ORDER BY partner_name");
        return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    }

    /** Partners assigned to a project or program, in PDF order. */
    function pl_assigned(mysqli $conn, string $kind, int $id): array
    {
        if ($id <= 0) {
            return [];
        }
        pl_ensure_schema($conn);
        [$table, $col] = pl_link_table($kind);
        $pos = pl_has_column($conn, $table, 'pdf_position') ? 'l.pdf_position' : "NULL";
        $ord = pl_has_column($conn, $table, 'sort_order') ? 'l.sort_order' : '0';
        $logo = pl_has_column($conn, 'partners', 'logo') ? 'p.logo' : 'NULL';
        $stmt = $conn->prepare("SELECT p.partner_id, p.partner_name, p.partner_type, {$logo} AS logo, l.role,
                {$pos} AS pdf_position, {$ord} AS sort_order
            FROM `{$table}` l JOIN partners p ON p.partner_id = l.partner_id
            WHERE l.`{$col}` = ?
            ORDER BY {$ord}, p.partner_name");
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as &$r) {
            $r['pdf_position'] = pl_clean_position($r['pdf_position']);
        }
        return $rows;
    }

    /**
     * Save the partner rows posted with a project / program form:
     * partners[n][partner_id | new_name, role, position, order] and an
     * optional logo upload partner_logo[n]. Returns messages for problems
     * that did not stop the save (e.g. a rejected logo).
     */
    function pl_save_assignments(mysqli $conn, string $kind, int $id, array $post, array $files): array
    {
        if ($id <= 0 || !isset($post['partners_submitted'])) {
            return [];
        }
        pl_ensure_schema($conn);
        [$table, $col] = pl_link_table($kind);
        $hasExtra = pl_has_column($conn, $table, 'pdf_position') && pl_has_column($conn, $table, 'sort_order');
        $problems = [];
        $rows = [];
        foreach ((array)($post['partners'] ?? []) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $partnerId = (int)($row['partner_id'] ?? 0);
            $newName = trim((string)($row['new_name'] ?? ''));
            if ($partnerId <= 0 && $newName !== '') {
                $partnerId = pl_find_or_create_partner($conn, mb_substr($newName, 0, 200));
            }
            if ($partnerId <= 0 || isset($rows[$partnerId])) {
                continue;
            }
            $file = pl_uploaded($files, 'partner_logo', $index);
            if ($file !== null) {
                try {
                    pl_set_partner_logo($conn, $partnerId, $file);
                } catch (InvalidArgumentException $e) {
                    $problems[] = $e->getMessage();
                }
            }
            $rows[$partnerId] = [
                'role' => mb_substr(trim((string)($row['role'] ?? '')), 0, 100),
                'position' => pl_clean_position((string)($row['position'] ?? '')),
                'order' => max(0, min(999, (int)($row['order'] ?? 0))),
            ];
        }

        $del = $conn->prepare("DELETE FROM `{$table}` WHERE `{$col}` = ?");
        $del->bind_param('i', $id);
        $del->execute();
        $del->close();

        $sql = $hasExtra
            ? "INSERT INTO `{$table}` (`{$col}`, partner_id, role, pdf_position, sort_order) VALUES (?, ?, NULLIF(?, ''), ?, ?)"
            : "INSERT INTO `{$table}` (`{$col}`, partner_id, role) VALUES (?, ?, NULLIF(?, ''))";
        $ins = $conn->prepare($sql);
        foreach ($rows as $partnerId => $r) {
            if ($hasExtra) {
                $ins->bind_param('iissi', $id, $partnerId, $r['role'], $r['position'], $r['order']);
            } else {
                $ins->bind_param('iis', $id, $partnerId, $r['role']);
            }
            try {
                $ins->execute();
            } catch (Throwable $e) {
                $problems[] = 'A partner could not be linked: ' . $e->getMessage();
            }
        }
        $ins->close();
        return $problems;
    }

    /** Partner by name (case-insensitive), added as an Implementing partner when new. */
    function pl_find_or_create_partner(mysqli $conn, string $name): int
    {
        $stmt = $conn->prepare('SELECT partner_id FROM partners WHERE LOWER(partner_name) = LOWER(?) LIMIT 1');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $found = (int)($stmt->get_result()->fetch_assoc()['partner_id'] ?? 0);
        $stmt->close();
        if ($found > 0) {
            return $found;
        }
        $stmt = $conn->prepare("INSERT INTO partners (partner_name, partner_type, created_at) VALUES (?, 'Implementing', NOW())");
        $stmt->bind_param('s', $name);
        $ok = $stmt->execute();
        $newId = $ok ? (int)$conn->insert_id : 0;
        $stmt->close();
        if ($newId > 0 && function_exists('log_action')) {
            log_action((int)($_SESSION['user_id'] ?? 0), 'Add Partner', 'partners', $newId, 'Added partner: ' . $name);
        }
        return $newId;
    }

    /**
     * Logos to draw on a PDF for a project and/or program, for ims_brand_pdf():
     * list of ['file' => absolute path, 'position' => key, 'name' => partner].
     * Partners without a logo, or set to "Not on PDFs", are left out.
     */
    function pl_pdf_logos(mysqli $conn, int $projectId = 0, int $programId = 0): array
    {
        $out = [];
        $seen = [];
        $gd = extension_loaded('gd');
        foreach ([['project', $projectId], ['program', $programId]] as [$kind, $id]) {
            try {
                $assigned = pl_assigned($conn, $kind, (int)$id);
            } catch (Throwable $e) {
                // A report must still be produced when the partner tables are unavailable.
                error_log('partner-logos: ' . $e->getMessage());
                $assigned = [];
            }
            foreach ($assigned as $p) {
                $file = pl_logo_file($p['logo'] ?? '');
                if ($file === null || $p['pdf_position'] === 'hidden' || isset($seen[$p['partner_id']])) {
                    continue;
                }
                // Dompdf needs GD for PNG / WebP; JPEG works without it.
                if (!$gd && !preg_match('/\.jpe?g$/i', $file)) {
                    continue;
                }
                $seen[$p['partner_id']] = true;
                $out[] = ['file' => $file, 'position' => $p['pdf_position'], 'name' => (string)$p['partner_name']];
            }
        }
        return $out;
    }
}
