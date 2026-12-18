<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Communications tracker: content plan/log + media coverage log
|--------------------------------------------------------------------------
| Tables (auto-created, see database/migrations/2026_12_18_comms_tracker.sql):
|   comms_content   social posts, stories, newsletters... with status,
|                   owner, dates, link and reach / engagement figures
|   comms_media     press and media mentions of the organisation
|
| Permissions (ims_allowed):
|   comms_tracker.view     open the page and its summary
|   comms_tracker.manage   add and edit content and media entries
|   comms_tracker.delete   delete entries
| The roles come from includes/area-roles.php.
*/

const CT_TYPES = ['Social media post', 'Story / blog', 'Newsletter', 'Press release', 'Event coverage', 'Video', 'Photo album',
    'Report / publication', 'Campaign', 'Website update', 'Other'];
const CT_CHANNELS = ['Facebook', 'X (Twitter)', 'LinkedIn', 'Instagram', 'TikTok', 'YouTube', 'WhatsApp', 'Website', 'Email', 'Radio / TV', 'Print'];
const CT_STATUSES = ['Idea', 'Drafting', 'In review', 'Scheduled', 'Published', 'Cancelled'];
const CT_MEDIA_TYPES = ['Online news', 'Newspaper', 'TV', 'Radio', 'Podcast', 'Blog', 'Social media'];
const CT_TONES = ['Positive', 'Neutral', 'Negative'];

if (!function_exists('ct_ensure_schema')) {
    function ct_ensure_schema(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $ready = $conn->query(
                "CREATE TABLE IF NOT EXISTS comms_content (
                    item_id INT AUTO_INCREMENT PRIMARY KEY,
                    title VARCHAR(190) NOT NULL,
                    content_type VARCHAR(40) NOT NULL,
                    channels VARCHAR(255) NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'Idea',
                    owner_id INT NULL,
                    project_name VARCHAR(190) NULL,
                    due_date DATE NULL,
                    published_on DATE NULL,
                    link VARCHAR(500) NULL,
                    reach INT UNSIGNED NULL,
                    engagements INT UNSIGNED NULL,
                    notes TEXT NULL,
                    created_by INT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_ct_status (status),
                    KEY idx_ct_owner (owner_id),
                    KEY idx_ct_published (published_on)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            ) && $conn->query(
                "CREATE TABLE IF NOT EXISTS comms_media (
                    media_id INT AUTO_INCREMENT PRIMARY KEY,
                    outlet VARCHAR(190) NOT NULL,
                    media_type VARCHAR(40) NOT NULL,
                    coverage_date DATE NOT NULL,
                    headline VARCHAR(255) NOT NULL,
                    link VARCHAR(500) NULL,
                    tone VARCHAR(20) NOT NULL DEFAULT 'Neutral',
                    project_name VARCHAR(190) NULL,
                    notes TEXT NULL,
                    created_by INT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_ct_media_date (coverage_date)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            error_log('comms tracker schema: ' . $e->getMessage());
            $ready = false;
        }

        return (bool)$ready;
    }

    function ct_roles(string $what): array
    {
        $team = ['Administrator', 'Communications Lead', 'Communications Officer', 'Social Media Officer', 'Media and Content Officer'];
        return match ($what) {
            'view'   => array_merge($team, ['Executive Director', 'Programs Lead', 'Program Director']),
            'manage' => $team,
            'delete' => ['Administrator', 'Communications Lead'],
            default  => ['Administrator'],
        };
    }

    function ct_can(string $what): bool
    {
        $labels = [
            'view'   => 'Open the Communications tracker and its monthly summary',
            'manage' => 'Add and edit communications content and media coverage',
            'delete' => 'Delete communications content and media coverage entries',
        ];
        return function_exists('ims_allowed') && ims_allowed('comms_tracker.' . $what, ct_roles($what), $labels[$what] ?? '');
    }

    function ct_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt || ($types !== '' && !$stmt->bind_param($types, ...$params)) || !$stmt->execute()) {
            throw new RuntimeException('comms tracker: ' . ($stmt ? $stmt->error : $conn->error));
        }
        $result = $stmt->get_result();
        $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    function ct_exec(mysqli $conn, string $sql, string $types, array $params): int
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt || !$stmt->bind_param($types, ...$params) || !$stmt->execute()) {
            throw new RuntimeException('comms tracker: ' . ($stmt ? $stmt->error : $conn->error));
        }
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    }

    function ct_text(array $in, string $key, int $max = 190): string
    {
        return mb_substr(trim((string)(is_scalar($in[$key] ?? null) ? $in[$key] : '')), 0, $max);
    }

    function ct_date(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string)$value) : '';
        $d = $value !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }

    /** A whole number >= 0 from "12,500"; null when blank. False when not a number. */
    function ct_count(mixed $value): int|null|false
    {
        $value = str_replace([',', ' '], '', is_scalar($value) ? trim((string)$value) : '');
        if ($value === '') {
            return null;
        }
        return ctype_digit($value) && strlen($value) <= 9 ? (int)$value : false;
    }

    function ct_link(string $link): ?string
    {
        if ($link === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $link)) {
            $link = 'https://' . $link;
        }
        return filter_var($link, FILTER_VALIDATE_URL) ? $link : null;
    }

    /** Staff and team members who can own content: user_id => name. */
    function ct_people(mysqli $conn): array
    {
        require_once __DIR__ . '/safeguarding.php';
        return sg_staff($conn);
    }

    /** Content items; filters: status (open|overdue|published|<status>), type, channel, owner, month (YYYY-MM), q. */
    function ct_content(mysqli $conn, array $f = []): array
    {
        $where = [];
        $types = '';
        $params = [];
        $status = (string)($f['status'] ?? 'open');
        if ($status === 'open') {
            $where[] = "c.status NOT IN ('Published', 'Cancelled')";
        } elseif ($status === 'overdue') {
            $where[] = "c.status NOT IN ('Published', 'Cancelled') AND c.due_date < CURDATE()";
        } elseif (in_array($status, CT_STATUSES, true)) {
            $where[] = 'c.status = ?';
            $types .= 's';
            $params[] = $status;
        }
        if (in_array($f['type'] ?? '', CT_TYPES, true)) {
            $where[] = 'c.content_type = ?';
            $types .= 's';
            $params[] = $f['type'];
        }
        if (in_array($f['channel'] ?? '', CT_CHANNELS, true)) {
            $where[] = 'FIND_IN_SET(?, c.channels) > 0';
            $types .= 's';
            $params[] = $f['channel'];
        }
        if ((int)($f['owner'] ?? 0) > 0) {
            $where[] = 'c.owner_id = ?';
            $types .= 'i';
            $params[] = (int)$f['owner'];
        }
        if (preg_match('/^\d{4}-\d{2}$/', (string)($f['month'] ?? ''))) {
            $where[] = "DATE_FORMAT(COALESCE(c.published_on, c.due_date), '%Y-%m') = ?";
            $types .= 's';
            $params[] = $f['month'];
        }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(c.title LIKE ? OR c.project_name LIKE ? OR c.notes LIKE ?)';
            $like = '%' . $q . '%';
            $types .= 'sss';
            array_push($params, $like, $like, $like);
        }

        return ct_rows($conn,
            'SELECT c.*, u.full_name AS owner_name FROM comms_content c LEFT JOIN users u ON u.user_id = c.owner_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . " ORDER BY (c.status IN ('Published', 'Cancelled')), COALESCE(c.due_date, c.published_on) IS NULL,
                       CASE WHEN c.status IN ('Published', 'Cancelled') THEN NULL ELSE c.due_date END,
                       c.published_on DESC, c.item_id DESC LIMIT 1000",
            $types, $params);
    }

    function ct_item(mysqli $conn, int $id): ?array
    {
        return $id > 0 ? (ct_rows($conn, 'SELECT * FROM comms_content WHERE item_id = ?', 'i', [$id])[0] ?? null) : null;
    }

    /** Save a content item (new when $id = 0). ['id'] or ['error']. */
    function ct_save_content(mysqli $conn, int $id, array $in, int $uid): array
    {
        $title = ct_text($in, 'title');
        $type = ct_text($in, 'content_type', 40);
        $status = ct_text($in, 'status', 20);
        $channels = array_values(array_intersect(CT_CHANNELS, array_map('strval', (array)($in['channels'] ?? []))));
        $owner = (int)($in['owner_id'] ?? 0);
        $due = ct_date($in['due_date'] ?? '');
        $published = ct_date($in['published_on'] ?? '');
        $link = ct_link(ct_text($in, 'link', 500));
        $reach = ct_count($in['reach'] ?? '');
        $engagements = ct_count($in['engagements'] ?? '');

        if ($title === '') {
            return ['error' => 'Give the content a title.'];
        }
        if (!in_array($type, CT_TYPES, true) || !in_array($status, CT_STATUSES, true)) {
            return ['error' => 'Choose a type and status from the lists.'];
        }
        if ($owner > 0 && !isset(ct_people($conn)[$owner])) {
            return ['error' => 'Choose a member of staff as the owner.'];
        }
        if ($link === null) {
            return ['error' => 'The link is not a web address.'];
        }
        if ($reach === false || $engagements === false) {
            return ['error' => 'Reach and engagement must be whole numbers.'];
        }
        if ($status === 'Published' && $published === null) {
            $published = date('Y-m-d');
        }
        if ($published !== null && $published > date('Y-m-d')) {
            return ['error' => 'The published date cannot be in the future. Use "Scheduled" and the due date instead.'];
        }

        $channelText = implode(',', $channels);
        $project = ct_text($in, 'project_name');
        $notes = ct_text($in, 'notes', 5000);
        $ownerId = $owner > 0 ? $owner : null;
        $values = [$title, $type, $channelText, $status, $ownerId, $project, $due, $published, $link, $reach, $engagements, $notes];
        if ($id > 0) {
            ct_exec($conn,
                "UPDATE comms_content SET title = ?, content_type = ?, channels = NULLIF(?, ''), status = ?, owner_id = ?, project_name = NULLIF(?, ''),
                        due_date = ?, published_on = ?, link = NULLIF(?, ''), reach = ?, engagements = ?, notes = NULLIF(?, '') WHERE item_id = ?",
                'ssssissssiisi', array_merge($values, [$id]));
            return ['id' => $id];
        }

        return ['id' => ct_exec($conn,
            "INSERT INTO comms_content (title, content_type, channels, status, owner_id, project_name, due_date, published_on, link, reach, engagements, notes, created_by)
             VALUES (?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), ?)",
            'ssssissssiisi', array_merge($values, [$uid]))];
    }

    /** Media mentions; filters: tone, type, month, q. */
    function ct_media(mysqli $conn, array $f = []): array
    {
        $where = [];
        $types = '';
        $params = [];
        if (in_array($f['tone'] ?? '', CT_TONES, true)) {
            $where[] = 'tone = ?';
            $types .= 's';
            $params[] = $f['tone'];
        }
        if (in_array($f['mtype'] ?? '', CT_MEDIA_TYPES, true)) {
            $where[] = 'media_type = ?';
            $types .= 's';
            $params[] = $f['mtype'];
        }
        if (preg_match('/^\d{4}-\d{2}$/', (string)($f['month'] ?? ''))) {
            $where[] = "DATE_FORMAT(coverage_date, '%Y-%m') = ?";
            $types .= 's';
            $params[] = $f['month'];
        }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(outlet LIKE ? OR headline LIKE ? OR project_name LIKE ?)';
            $like = '%' . $q . '%';
            $types .= 'sss';
            array_push($params, $like, $like, $like);
        }

        return ct_rows($conn, 'SELECT * FROM comms_media' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY coverage_date DESC, media_id DESC LIMIT 1000', $types, $params);
    }

    function ct_media_item(mysqli $conn, int $id): ?array
    {
        return $id > 0 ? (ct_rows($conn, 'SELECT * FROM comms_media WHERE media_id = ?', 'i', [$id])[0] ?? null) : null;
    }

    function ct_save_media(mysqli $conn, int $id, array $in, int $uid): array
    {
        $outlet = ct_text($in, 'outlet');
        $type = ct_text($in, 'media_type', 40);
        $date = ct_date($in['coverage_date'] ?? '');
        $headline = ct_text($in, 'headline', 255);
        $tone = ct_text($in, 'tone', 20);
        $link = ct_link(ct_text($in, 'link', 500));
        if ($outlet === '' || $headline === '') {
            return ['error' => 'Give the outlet and the headline.'];
        }
        if (!in_array($type, CT_MEDIA_TYPES, true) || !in_array($tone, CT_TONES, true)) {
            return ['error' => 'Choose the media type and tone from the lists.'];
        }
        if ($date === null || $date > date('Y-m-d')) {
            return ['error' => 'Give the date of the coverage (not in the future).'];
        }
        if ($link === null) {
            return ['error' => 'The link is not a web address.'];
        }
        $project = ct_text($in, 'project_name');
        $notes = ct_text($in, 'notes', 5000);
        $values = [$outlet, $type, $date, $headline, $link, $tone, $project, $notes];
        if ($id > 0) {
            ct_exec($conn,
                "UPDATE comms_media SET outlet = ?, media_type = ?, coverage_date = ?, headline = ?, link = NULLIF(?, ''), tone = ?,
                        project_name = NULLIF(?, ''), notes = NULLIF(?, '') WHERE media_id = ?",
                'ssssssssi', array_merge($values, [$id]));
            return ['id' => $id];
        }

        return ['id' => ct_exec($conn,
            "INSERT INTO comms_media (outlet, media_type, coverage_date, headline, link, tone, project_name, notes, created_by)
             VALUES (?, ?, ?, ?, NULLIF(?, ''), ?, NULLIF(?, ''), NULLIF(?, ''), ?)",
            'ssssssssi', array_merge($values, [$uid]))];
    }

    /** Summary of one month (YYYY-MM): published content by type and channel, reach, open work, media by tone. */
    function ct_summary(mysqli $conn, string $month): array
    {
        $published = ct_rows($conn,
            "SELECT content_type, channels, reach, engagements FROM comms_content
              WHERE status = 'Published' AND DATE_FORMAT(published_on, '%Y-%m') = ?", 's', [$month]);
        $byType = [];
        $byChannel = [];
        $reach = 0;
        $engagements = 0;
        foreach ($published as $r) {
            $byType[$r['content_type']] = ($byType[$r['content_type']] ?? 0) + 1;
            foreach (array_filter(explode(',', (string)$r['channels'])) as $channel) {
                $byChannel[$channel] = ($byChannel[$channel] ?? 0) + 1;
            }
            $reach += (int)$r['reach'];
            $engagements += (int)$r['engagements'];
        }
        arsort($byType);
        arsort($byChannel);

        $open = ct_rows($conn,
            "SELECT SUM(status NOT IN ('Published', 'Cancelled')) AS open_items,
                    SUM(status NOT IN ('Published', 'Cancelled') AND due_date < CURDATE()) AS overdue
               FROM comms_content")[0] ?? [];
        $media = ct_rows($conn,
            "SELECT tone, COUNT(*) AS n FROM comms_media WHERE DATE_FORMAT(coverage_date, '%Y-%m') = ? GROUP BY tone", 's', [$month]);
        $tones = array_fill_keys(CT_TONES, 0);
        foreach ($media as $m) {
            $tones[$m['tone']] = (int)$m['n'];
        }

        return [
            'published'   => count($published),
            'by_type'     => $byType,
            'by_channel'  => $byChannel,
            'reach'       => $reach,
            'engagements' => $engagements,
            'open'        => (int)($open['open_items'] ?? 0),
            'overdue'     => (int)($open['overdue'] ?? 0),
            'media'       => array_sum($tones),
            'tones'       => $tones,
        ];
    }

    /** Last $n months as YYYY-MM => "Dec 2026", newest first. */
    function ct_months(int $n = 18): array
    {
        $out = [];
        $d = new DateTimeImmutable('first day of this month');
        for ($i = 0; $i < $n; $i++) {
            $m = $d->modify("-{$i} months");
            $out[$m->format('Y-m')] = $m->format('M Y');
        }
        return $out;
    }

    /** CSV download of content or media rows (exits). */
    function ct_csv(string $name, array $headings, array $rows): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $name . '-' . date('Y-m-d') . '.csv');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $put = function_exists('ims_fputcsv') ? 'ims_fputcsv' : static fn($h, array $r) => fputcsv($h, $r);
        $put($out, $headings);
        foreach ($rows as $row) {
            $put($out, $row);
        }
        fclose($out);
        exit;
    }
}
