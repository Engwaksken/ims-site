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

/**
 * One entry per table: its columns under common names, and the filters as [where, types, params].
 * Each table is asked on its own, so counts and lists never have to build one big joined list.
 */
function als_parts(mysqli $conn, bool $withAudit, array $f = []): array
{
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

    foreach ($parts as &$p) {
        $where = ['1=1'];
        $types = '';
        $params = [];
        $add = static function (string $cond, string $type, mixed ...$values) use (&$where, &$types, &$params): void {
            $where[] = $cond;
            $types .= $type;
            array_push($params, ...$values);
        };
        if (!empty($f['user'])) {
            $add('s.user_id = ?', 'i', $f['user']);
        }
        if (($f['action'] ?? '') !== '') {
            $add('s.action = ?', 's', $f['action']);
        }
        if (($f['module'] ?? '') !== '') {
            $add($p['module'] . ' = ?', 's', $f['module']);
        }
        if (($f['date_from'] ?? '') !== '') {
            $add($p['time'] . ' >= ?', 's', $f['date_from'] . ' 00:00:00');
        }
        if (($f['date_to'] ?? '') !== '') {
            $add($p['time'] . ' < DATE_ADD(?, INTERVAL 1 DAY)', 's', $f['date_to']);
        }
        if (($f['search'] ?? '') !== '') {
            $like = '%' . $f['search'] . '%';
            $add('(' . $p['text'] . ' LIKE ? OR s.user_id IN (SELECT user_id FROM users WHERE full_name LIKE ? OR username LIKE ?))', 'sss', $like, $like, $like);
        }
        $p += ['where' => implode(' AND ', $where), 'types' => $types, 'params' => $params];
        unset($add);
    }
    unset($p);
    return $parts;
}

/** Matching rows, newest first, with the person's name and role. False when a query fails. */
function als_rows(mysqli $conn, bool $withAudit, array $filters, int $limit, int $offset = 0): array|false
{
    $all = [];
    foreach (als_parts($conn, $withAudit, $filters) as $p) {
        // The newest limit+offset of each table always include this page of the combined list.
        $rows = als_run($conn, "SELECT {$p['key']} AS log_key, s.user_id, s.action, {$p['module']} AS module, {$p['text']} AS description,
                s.record_id, s.ip_address, {$p['time']} AS action_time
            FROM {$p['table']} s WHERE {$p['where']}
            ORDER BY {$p['time']} DESC LIMIT " . ($limit + $offset), $p['types'], $p['params']);
        if ($rows === false) {
            return false;
        }
        $all = $all ? array_merge($all, $rows) : $rows;
    }
    usort($all, static fn(array $a, array $b): int => strcmp((string)$b['action_time'], (string)$a['action_time']));
    $all = array_slice($all, $offset, $limit);

    $people = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', array_column($all, 'user_id')))));
    if ($ids) {
        foreach (als_run($conn, 'SELECT user_id, full_name, username, role FROM users WHERE user_id IN (' . implode(',', $ids) . ')') ?: [] as $u) {
            $people[(int)$u['user_id']] = $u;
        }
    }
    foreach ($all as &$row) {
        $u = $people[(int)$row['user_id']] ?? [];
        $row += ['full_name' => $u['full_name'] ?? null, 'username' => $u['username'] ?? null, 'role' => $u['role'] ?? null];
    }
    return $all;
}

function als_count(mysqli $conn, bool $withAudit, array $filters): int
{
    $n = 0;
    foreach (als_parts($conn, $withAudit, $filters) as $p) {
        $n += (int)(als_run($conn, "SELECT COUNT(*) AS n FROM {$p['table']} s WHERE {$p['where']}", $p['types'], $p['params'])[0]['n'] ?? 0);
    }
    return $n;
}

/** Actions or modules for the filter lists: ['actions' => [...], 'modules' => [...]]. */
function als_choices(mysqli $conn, bool $withAudit): array
{
    $found = ['actions' => [], 'modules' => []];
    foreach (als_parts($conn, $withAudit) as $p) {
        foreach (['actions' => 's.action', 'modules' => $p['module']] as $what => $column) {
            foreach (als_run($conn, "SELECT DISTINCT $column AS v FROM {$p['table']} s WHERE $column <> ''") ?: [] as $r) {
                $found[$what][mb_strtolower((string)$r['v'])] ??= (string)$r['v'];
            }
        }
    }
    return array_map(static function (array $list): array {
        ksort($list, SORT_STRING);
        return array_values($list);
    }, $found);
}

/** Figures at the top of the page. */
function als_stats(mysqli $conn, bool $withAudit): array
{
    $stats = ['total_actions' => 0, 'today_actions' => 0, 'week_actions' => 0, 'month_actions' => 0];
    $users = $days = [];
    foreach (als_parts($conn, $withAudit) as $p) {
        // Grouped once per person and day, then added up here.
        $rows = als_run($conn, "SELECT s.user_id, DATE({$p['time']}) AS d, COUNT(*) AS n,
                SUM({$p['time']} >= CURDATE()) AS today, SUM({$p['time']} >= DATE_SUB(NOW(), INTERVAL 7 DAY)) AS week,
                SUM({$p['time']} >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS month
            FROM {$p['table']} s GROUP BY s.user_id, d") ?: [];
        foreach ($rows as $r) {
            $stats['total_actions'] += (int)$r['n'];
            $stats['today_actions'] += (int)$r['today'];
            $stats['week_actions'] += (int)$r['week'];
            $stats['month_actions'] += (int)$r['month'];
            if ($r['user_id'] !== null) {
                $users[$r['user_id']] = true;
            }
            if ($r['d'] !== null) {
                $days[$r['d']] = true;
            }
        }
    }
    return $stats + ['unique_users' => count($users), 'active_days' => count($days)];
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
