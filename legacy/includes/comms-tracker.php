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
            // Added 2026-12-18: per-post figures and weekly / monthly channel figures.
            $ready = $ready && ct_add_columns($conn, 'comms_content', [
                'views' => 'INT UNSIGNED NULL', 'likes' => 'INT UNSIGNED NULL', 'comments' => 'INT UNSIGNED NULL',
                'shares' => 'INT UNSIGNED NULL', 'clicks' => 'INT UNSIGNED NULL',
            ]) && $conn->query(
                "CREATE TABLE IF NOT EXISTS comms_metrics (
                    metric_id INT AUTO_INCREMENT PRIMARY KEY,
                    period_type VARCHAR(10) NOT NULL,
                    period_start DATE NOT NULL,
                    channel VARCHAR(40) NOT NULL,
                    followers INT UNSIGNED NULL,
                    new_followers INT UNSIGNED NULL,
                    posts INT UNSIGNED NULL,
                    reach INT UNSIGNED NULL,
                    impressions INT UNSIGNED NULL,
                    views INT UNSIGNED NULL,
                    likes INT UNSIGNED NULL,
                    comments INT UNSIGNED NULL,
                    shares INT UNSIGNED NULL,
                    clicks INT UNSIGNED NULL,
                    website_users INT UNSIGNED NULL,
                    new_users INT UNSIGNED NULL,
                    sessions INT UNSIGNED NULL,
                    pageviews INT UNSIGNED NULL,
                    avg_engagement_sec INT UNSIGNED NULL,
                    engagement_rate DECIMAL(5,2) NULL,
                    notes TEXT NULL,
                    updated_by INT NULL,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_ct_metric (period_type, period_start, channel)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            error_log('comms tracker schema: ' . $e->getMessage());
            $ready = false;
        }

        return (bool)$ready;
    }

    /** Adds the columns a table is missing. */
    function ct_add_columns(mysqli $conn, string $table, array $columns): bool
    {
        $have = [];
        $res = $conn->query("SHOW COLUMNS FROM `{$table}`");
        while ($res && ($c = $res->fetch_assoc())) {
            $have[$c['Field']] = true;
        }
        foreach ($columns as $name => $definition) {
            if (!isset($have[$name]) && !$conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}")) {
                return false;
            }
        }
        return true;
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
            throw new RuntimeException('comms tracker: ' . ($stmt ? ims_db_error($stmt->error) : ims_db_error($conn->error)));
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
            throw new RuntimeException('comms tracker: ' . ($stmt ? ims_db_error($stmt->error) : ims_db_error($conn->error)));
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
        $figures = [];
        foreach (['views', 'likes', 'comments', 'shares', 'clicks'] as $f) {
            $figures[$f] = ct_count($in[$f] ?? '');
        }
        // Engagements = likes + comments + shares + clicks when any of them is given.
        $parts = array_filter([$figures['likes'], $figures['comments'], $figures['shares'], $figures['clicks']], 'is_int');
        $engagements = $parts ? array_sum($parts) : ct_count($in['engagements'] ?? '');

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
        if ($reach === false || $engagements === false || in_array(false, $figures, true)) {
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
        $values = [$title, $type, $channelText, $status, $ownerId, $project, $due, $published, $link, $reach, $engagements, $notes,
            $figures['views'], $figures['likes'], $figures['comments'], $figures['shares'], $figures['clicks']];
        $types = 'ssssissssiisiiiii';
        if ($id > 0) {
            ct_exec($conn,
                "UPDATE comms_content SET title = ?, content_type = ?, channels = NULLIF(?, ''), status = ?, owner_id = ?, project_name = NULLIF(?, ''),
                        due_date = ?, published_on = ?, link = NULLIF(?, ''), reach = ?, engagements = ?, notes = NULLIF(?, ''),
                        views = ?, likes = ?, comments = ?, shares = ?, clicks = ? WHERE item_id = ?",
                $types . 'i', array_merge($values, [$id]));
            return ['id' => $id];
        }

        return ['id' => ct_exec($conn,
            "INSERT INTO comms_content (title, content_type, channels, status, owner_id, project_name, due_date, published_on, link, reach, engagements, notes,
                                        views, likes, comments, shares, clicks, created_by)
             VALUES (?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), ?, ?, ?, ?, ?, ?)",
            $types . 'i', array_merge($values, [$uid]))];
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

    /** Counts for the Content tab's stat cards (whole tracker, not the filtered list). */
    function ct_content_totals(mysqli $conn): array
    {
        $rows = ct_rows($conn,
            "SELECT SUM(status NOT IN ('Published', 'Cancelled')) AS open_items,
                    SUM(status NOT IN ('Published', 'Cancelled') AND due_date < CURDATE()) AS overdue,
                    SUM(status NOT IN ('Published', 'Cancelled') AND due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)) AS due_week,
                    SUM(status = 'Published' AND published_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS published_month,
                    SUM(CASE WHEN status = 'Published' AND published_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN reach END) AS reach_month,
                    SUM(CASE WHEN status = 'Published' AND published_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN engagements END) AS engagements_month
               FROM comms_content");
        return array_map('intval', $rows[0] ?? []);
    }

    /** Counts for the Media coverage tab's stat cards. */
    function ct_media_totals(mysqli $conn): array
    {
        $rows = ct_rows($conn,
            "SELECT SUM(coverage_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS month,
                    SUM(YEAR(coverage_date) = YEAR(CURDATE())) AS year,
                    SUM(YEAR(coverage_date) = YEAR(CURDATE()) AND tone = 'Positive') AS positive_year,
                    SUM(YEAR(coverage_date) = YEAR(CURDATE()) AND tone = 'Negative') AS negative_year,
                    COUNT(DISTINCT CASE WHEN YEAR(coverage_date) = YEAR(CURDATE()) THEN outlet END) AS outlets_year
               FROM comms_media");
        return array_map('intval', $rows[0] ?? []);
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

/*
|--------------------------------------------------------------------------
| Channel figures (weekly or monthly) and the weekly / monthly report
|--------------------------------------------------------------------------
| Staff copy the figures from each platform's insights (Meta Business Suite,
| LinkedIn / X / TikTok / YouTube analytics, Google Analytics, the email
| tool) once a week or once a month. A monthly report uses the month's own
| figures for a channel when they were entered, else adds up its weeks
| (followers: the latest week; rates and times: the average).
*/
if (!function_exists('ct_metric_channels')) {
    /** channel => [kind, icon, where to find the figures]. */
    function ct_metric_channels(): array
    {
        return [
            'Facebook'    => ['social', 'fa-brands fa-facebook', 'Meta Business Suite > Insights'],
            'Instagram'   => ['social', 'fa-brands fa-instagram', 'Meta Business Suite > Insights'],
            'LinkedIn'    => ['social', 'fa-brands fa-linkedin', 'Company page > Analytics'],
            'X (Twitter)' => ['social', 'fa-brands fa-x-twitter', 'analytics.x.com or the post analytics'],
            'TikTok'      => ['social', 'fa-brands fa-tiktok', 'TikTok Studio > Analytics'],
            'YouTube'     => ['social', 'fa-brands fa-youtube', 'YouTube Studio > Analytics'],
            'WhatsApp'    => ['social', 'fa-brands fa-whatsapp', 'Channel insights'],
            'Website'     => ['website', 'fa-solid fa-globe', 'Google Analytics 4 > Reports > Acquisition / Engagement'],
            'Email'       => ['email', 'fa-solid fa-envelope', 'Your email tool (e.g. Mailchimp) > Reports'],
        ];
    }

    /** Fields per kind of channel: column => label. */
    function ct_metric_fields(string $kind, string $channel = ''): array
    {
        return match ($kind) {
            'website' => [
                'website_users' => 'Users', 'new_users' => 'New users', 'sessions' => 'Sessions', 'pageviews' => 'Views (page views)',
                'avg_engagement_sec' => 'Avg. engagement time (seconds)', 'engagement_rate' => 'Engagement rate (%)',
            ],
            'email' => [
                'followers' => 'Subscribers', 'new_followers' => 'New subscribers', 'posts' => 'Emails sent', 'views' => 'Opens', 'clicks' => 'Clicks',
            ],
            default => [
                'followers' => $channel === 'YouTube' ? 'Subscribers' : 'Followers (end of period)', 'new_followers' => 'New followers',
                'posts' => $channel === 'YouTube' ? 'Videos posted' : 'Posts', 'reach' => 'Reach', 'impressions' => 'Impressions',
                'views' => 'Views', 'likes' => 'Likes / reactions', 'comments' => 'Comments', 'shares' => 'Shares / reposts', 'clicks' => 'Link clicks',
            ],
        };
    }

    /** Fields that are not added up over weeks. */
    function ct_metric_kept(): array
    {
        return ['followers' => 'last', 'avg_engagement_sec' => 'avg', 'engagement_rate' => 'avg'];
    }

    /** Start of the week (Monday) or month holding $date. */
    function ct_period_start(string $type, string $date): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: new DateTimeImmutable('today');
        return $type === 'month' ? $d->format('Y-m-01') : $d->modify('monday this week')->format('Y-m-d');
    }

    function ct_period_end(string $type, string $start): string
    {
        $d = new DateTimeImmutable($start);
        return $type === 'month' ? $d->format('Y-m-t') : $d->modify('+6 days')->format('Y-m-d');
    }

    function ct_period_previous(string $type, string $start): string
    {
        return (new DateTimeImmutable($start))->modify($type === 'month' ? '-1 month' : '-7 days')->format('Y-m-d');
    }

    function ct_period_label(string $type, string $start): string
    {
        $d = new DateTimeImmutable($start);
        if ($type === 'month') {
            return $d->format('F Y');
        }
        $end = $d->modify('+6 days');
        return 'Week of ' . $d->format('j M') . ' - ' . $end->format($d->format('M') === $end->format('M') ? 'j M Y' : 'j M Y');
    }

    /** Recent periods (start => label), newest first. */
    function ct_periods(string $type, int $n = 26): array
    {
        $out = [];
        $start = ct_period_start($type, date('Y-m-d'));
        for ($i = 0; $i < $n; $i++) {
            $out[$start] = ct_period_label($type, $start);
            $start = ct_period_previous($type, $start);
        }
        return $out;
    }

    /** Saved figures of one period: channel => row. */
    function ct_metrics_for(mysqli $conn, string $type, string $start): array
    {
        $out = [];
        foreach (ct_rows($conn, 'SELECT * FROM comms_metrics WHERE period_type = ? AND period_start = ?', 'ss', [$type, $start]) as $r) {
            $out[$r['channel']] = $r;
        }
        return $out;
    }

    /** Save the figures form: m[channel][field]. A channel left blank is removed. */
    function ct_save_metrics(mysqli $conn, string $type, string $start, array $posted, int $uid): array
    {
        $columns = ['followers', 'new_followers', 'posts', 'reach', 'impressions', 'views', 'likes', 'comments', 'shares', 'clicks',
            'website_users', 'new_users', 'sessions', 'pageviews', 'avg_engagement_sec', 'engagement_rate'];
        $saved = 0;
        $errors = [];
        foreach (ct_metric_channels() as $channel => [$kind]) {
            $in = is_array($posted[$channel] ?? null) ? $posted[$channel] : [];
            $values = array_fill_keys($columns, null);
            $any = false;
            foreach (array_keys(ct_metric_fields($kind, $channel)) as $field) {
                $raw = trim((string)(is_scalar($in[$field] ?? null) ? $in[$field] : ''));
                if ($raw === '') {
                    continue;
                }
                if ($field === 'engagement_rate') {
                    $num = str_replace(['%', ',', ' '], ['', '.', ''], $raw);
                    if (!is_numeric($num) || (float)$num < 0 || (float)$num > 100) {
                        $errors[] = "{$channel}: the engagement rate must be a percentage.";
                        continue;
                    }
                    $values[$field] = round((float)$num, 2);
                } else {
                    $n = ct_count($raw);
                    if ($n === false) {
                        $errors[] = "{$channel}: " . ct_metric_fields($kind, $channel)[$field] . ' must be a whole number.';
                        continue;
                    }
                    $values[$field] = $n;
                }
                $any = true;
            }
            $notes = mb_substr(trim((string)(is_scalar($in['notes'] ?? null) ? $in['notes'] : '')), 0, 2000);
            if (!$any && $notes === '') {
                ct_exec($conn, 'DELETE FROM comms_metrics WHERE period_type = ? AND period_start = ? AND channel = ?', 'sss', [$type, $start, $channel]);
                continue;
            }
            $params = array_merge([$type, $start, $channel], array_values($values), [$notes, $uid]);
            $marks = implode(', ', array_fill(0, count($params), '?'));
            $update = implode(', ', array_map(static fn(string $c): string => "`{$c}` = VALUES(`{$c}`)", array_merge($columns, ['notes', 'updated_by'])));
            ct_exec($conn,
                'INSERT INTO comms_metrics (period_type, period_start, channel, `' . implode('`, `', $columns) . "`, notes, updated_by)
                 VALUES ({$marks}) ON DUPLICATE KEY UPDATE {$update}",
                'sss' . str_repeat('i', 15) . 'd' . 'si', $params);
            $saved++;
        }

        return ['saved' => $saved, 'errors' => $errors];
    }

    /**
     * Figures per channel for a report period: the period's own row, or for
     * a month the weeks starting in it added up. channel => row + 'from_weeks'.
     */
    function ct_channel_figures(mysqli $conn, string $type, string $start): array
    {
        $out = ct_metrics_for($conn, $type, $start);
        if ($type !== 'month') {
            return $out;
        }
        $weeks = ct_rows($conn,
            "SELECT * FROM comms_metrics WHERE period_type = 'week' AND period_start BETWEEN ? AND ? ORDER BY period_start",
            'ss', [$start, ct_period_end('month', $start)]);
        $byChannel = [];
        foreach ($weeks as $w) {
            $byChannel[$w['channel']][] = $w;
        }
        $kept = ct_metric_kept();
        foreach ($byChannel as $channel => $rows) {
            if (isset($out[$channel])) {
                continue;
            }
            $sum = ['channel' => $channel, 'from_weeks' => count($rows)];
            foreach (['followers', 'new_followers', 'posts', 'reach', 'impressions', 'views', 'likes', 'comments', 'shares', 'clicks',
                'website_users', 'new_users', 'sessions', 'pageviews', 'avg_engagement_sec', 'engagement_rate'] as $f) {
                $vals = array_values(array_filter(array_column($rows, $f), static fn($v) => $v !== null));
                $sum[$f] = !$vals ? null : match ($kept[$f] ?? 'sum') {
                    'last' => end($vals),
                    'avg'  => round(array_sum($vals) / count($vals), 2),
                    default => array_sum($vals),
                };
            }
            $sum['notes'] = implode('; ', array_unique(array_filter(array_map('trim', array_map('strval', array_column($rows, 'notes'))))));
            $out[$channel] = $sum;
        }
        return $out;
    }

    /** likes + comments + shares + clicks (null when none given). */
    function ct_engagements(array $r): ?int
    {
        $parts = array_filter([$r['likes'] ?? null, $r['comments'] ?? null, $r['shares'] ?? null, $r['clicks'] ?? null], static fn($v) => $v !== null);
        return $parts ? (int)array_sum($parts) : null;
    }

    /** Change in percent from $before to $now; null when it cannot be worked out. */
    function ct_change(mixed $now, mixed $before): ?float
    {
        if ($now === null || $before === null || (float)$before == 0.0) {
            return null;
        }
        return round(((float)$now - (float)$before) / (float)$before * 100, 1);
    }

    /** Everything the weekly / monthly report shows. */
    function ct_report(mysqli $conn, string $type, string $start): array
    {
        $end = ct_period_end($type, $start);
        $prevStart = ct_period_previous($type, $start);
        $now = ct_channel_figures($conn, $type, $start);
        $before = ct_channel_figures($conn, $type, $prevStart);

        // Social channels added together, this period and the one before.
        $totals = static function (array $set): array {
            $t = ['followers' => 0, 'new_followers' => 0, 'posts' => 0, 'reach' => 0, 'impressions' => 0, 'views' => 0, 'engagements' => 0];
            foreach (ct_metric_channels() as $channel => [$kind]) {
                $r = $set[$channel] ?? null;
                if ($kind !== 'social' || !$r) {
                    continue;
                }
                foreach (['followers', 'new_followers', 'posts', 'reach', 'impressions', 'views'] as $f) {
                    $t[$f] += (int)($r[$f] ?? 0);
                }
                $t['engagements'] += (int)ct_engagements($r);
            }
            return $t;
        };
        $social = $totals($now);
        $socialBefore = $totals($before);

        $content = ct_rows($conn,
            "SELECT c.*, u.full_name AS owner_name FROM comms_content c LEFT JOIN users u ON u.user_id = c.owner_id
              WHERE c.status = 'Published' AND c.published_on BETWEEN ? AND ?
              ORDER BY COALESCE(c.engagements, 0) DESC, COALESCE(c.reach, 0) DESC, c.published_on DESC", 'ss', [$start, $end]);
        $byType = [];
        foreach ($content as $c) {
            $byType[$c['content_type']] = ($byType[$c['content_type']] ?? 0) + 1;
        }
        arsort($byType);
        $media = ct_rows($conn, 'SELECT * FROM comms_media WHERE coverage_date BETWEEN ? AND ? ORDER BY coverage_date DESC', 'ss', [$start, $end]);
        $tones = array_fill_keys(CT_TONES, 0);
        foreach ($media as $m) {
            $tones[$m['tone']] = ($tones[$m['tone']] ?? 0) + 1;
        }
        $open = ct_rows($conn,
            "SELECT SUM(status NOT IN ('Published', 'Cancelled')) AS open_items,
                    SUM(status NOT IN ('Published', 'Cancelled') AND due_date < CURDATE()) AS overdue,
                    SUM(status NOT IN ('Published', 'Cancelled') AND due_date BETWEEN ? AND ?) AS due_in_period
               FROM comms_content", 'ss', [$start, $end])[0] ?? [];

        return [
            'type' => $type, 'start' => $start, 'end' => $end, 'label' => ct_period_label($type, $start),
            'previous_label' => ct_period_label($type, $prevStart),
            'channels' => $now, 'before' => $before,
            'social' => $social, 'social_before' => $socialBefore,
            'content' => $content, 'by_type' => $byType,
            'media' => $media, 'tones' => $tones,
            'open' => (int)($open['open_items'] ?? 0), 'overdue' => (int)($open['overdue'] ?? 0), 'due_in_period' => (int)($open['due_in_period'] ?? 0),
        ];
    }
}
