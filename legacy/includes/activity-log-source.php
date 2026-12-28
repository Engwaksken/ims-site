<?php
declare(strict_types=1);

/*
| Where the Activity tab of activity_log.php (and its CSV export) reads from.
| Actions are saved in two tables: activity_log (bookings, spaces, reviews ...) and audit_log
| (log_action(): sign-ins, exports, HR, finance and most other modules). This reads both.
| audit_log is only for people with activity_log.usage: it covers modules, such as HR and
| safeguarding, that the page's other roles may not open.
| KPI wording is left out because the Executive Director's KPIs are private (kpi-privacy.php).
*/

/** Filters from the address: user, action, module, date_from, date_to, search. */
function als_filters(array $get): array
{
    $date = static fn(string $k): string => preg_match('/^\d{4}-\d{2}-\d{2}$/D', sanitize_input($get[$k] ?? '')) ? (string)$get[$k] : '';
    return [
        'user' => (int)(is_scalar($get['user'] ?? 0) ? ($get['user'] ?? 0) : 0),
        'action' => sanitize_input($get['action'] ?? ''),
        'module' => sanitize_input($get['module'] ?? ''),
        'date_from' => $date('date_from'),
        'date_to' => $date('date_to'),
        'search' => sanitize_input($get['search'] ?? ''),
    ];
}

/** [sql, types, params] of the matching rows as one list, to use as "FROM (sql) al". */
function als_source(mysqli $conn, bool $withAudit, array $f = []): array
{
    // The two tables may use different collations, which a UNION refuses to mix.
    $t = static fn(string $expr): string => "CONVERT($expr USING utf8mb4) COLLATE utf8mb4_unicode_ci";
    $key = sd_key($conn, 'activity_log');
    $parts = [[
        'table' => 'activity_log', 'key' => $key !== null ? "s.`$key`" : '0', 'time' => 's.action_time',
        'module' => 's.module', 'text' => 's.description',
    ]];
    // Where activity_log is only a view of audit_log, reading both would list everything twice.
    $view = $conn->query("SELECT 1 FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_log'");
    if ($withAudit && !($view && $view->num_rows > 0)) {
        $parts[] = [
            'table' => 'audit_log', 'key' => '0', 'time' => 's.created_at', 'module' => 's.table_name',
            'text' => "CASE WHEN s.table_name LIKE '%kpi%' OR s.action LIKE '%KPI%' THEN 'KPI details are not shown here' ELSE s.details END",
        ];
    }

    $sql = [];
    $types = '';
    $params = [];
    foreach ($parts as $p) {
        $where = ['1=1'];
        $add = static function (string $cond, string $type, mixed ...$values) use (&$where, &$types, &$params): void {
            $where[] = $cond;
            $types .= $type;
            array_push($params, ...$values);
        };
        if (!empty($f['user'])) {
            $add('s.user_id = ?', 'i', $f['user']);
        }
        if (($f['action'] ?? '') !== '') {
            $add($t('s.action') . ' = ?', 's', $f['action']);
        }
        if (($f['module'] ?? '') !== '') {
            $add($t($p['module']) . ' = ?', 's', $f['module']);
        }
        if (($f['date_from'] ?? '') !== '') {
            $add($p['time'] . ' >= ?', 's', $f['date_from'] . ' 00:00:00');
        }
        if (($f['date_to'] ?? '') !== '') {
            $add($p['time'] . ' < DATE_ADD(?, INTERVAL 1 DAY)', 's', $f['date_to']);
        }
        if (($f['search'] ?? '') !== '') {
            $like = '%' . $f['search'] . '%';
            $add('(' . $t($p['text']) . ' LIKE ? OR s.user_id IN (SELECT user_id FROM users WHERE full_name LIKE ? OR username LIKE ?))', 'sss', $like, $like, $like);
        }
        $sql[] = "SELECT {$p['key']} AS log_key, s.user_id, " . $t('s.action') . ' AS action, ' . $t($p['module']) . ' AS module, '
            . $t($p['text']) . " AS description, s.record_id, " . $t('s.ip_address') . " AS ip_address, {$p['time']} AS action_time
            FROM {$p['table']} s WHERE " . implode(' AND ', $where);
    }
    return [implode(' UNION ALL ', $sql), $types, $params];
}

/** Matching rows, newest first, with the person's name and role. False when the query fails. */
function als_rows(mysqli $conn, bool $withAudit, array $filters, int $limit, int $offset = 0): array|false
{
    [$source, $types, $params] = als_source($conn, $withAudit, $filters);
    return als_run($conn, "SELECT al.*, u.full_name, u.username, u.role
        FROM ($source) al LEFT JOIN users u ON u.user_id = al.user_id
        ORDER BY al.action_time DESC LIMIT $limit OFFSET $offset", $types, $params);
}

function als_count(mysqli $conn, bool $withAudit, array $filters): int
{
    [$source, $types, $params] = als_source($conn, $withAudit, $filters);
    return (int)(als_run($conn, "SELECT COUNT(*) AS n FROM ($source) al", $types, $params)[0]['n'] ?? 0);
}

function als_run(mysqli $conn, string $sql, string $types = '', array $params = []): array|false
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException($conn->error);
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            throw new RuntimeException($stmt->error);
        }
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('activity log query failed: ' . $e->getMessage());
        return false;
    }
}
