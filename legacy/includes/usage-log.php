<?php
declare(strict_types=1);

/*
| Who uses the system, and from where: a web browser or the phone app (Activity Log page).
| header.php calls ul_track() on every page a signed-in person opens. One row in usage_visits is
| one visit: it grows while the person keeps opening pages, and a new one starts after
| UL_VISIT_GAP_MINUTES without any. The phone app is recognised by the "IMSApp/" mark it adds to
| its browser name (mobile/lib/config.dart). Background pop-up checks are not visits.
| Sign-ins come from audit_log (log_action), so they also cover the time before visits were kept.
*/

const UL_VISIT_GAP_MINUTES = 30;
const UL_ONLINE_MINUTES = 15;
const UL_PERIODS = [1 => 'Today', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last 12 months'];
const UL_LIST_LIMIT = 500;
const UL_SIGNIN_ACTIONS = ['Login', 'Logout', 'Failed Login', 'Failed Verification'];

function ul_ensure_table(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS usage_visits (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        channel VARCHAR(10) NOT NULL DEFAULT 'web',
        device_type VARCHAR(20) NOT NULL DEFAULT '',
        device_model VARCHAR(80) NOT NULL DEFAULT '',
        os VARCHAR(40) NOT NULL DEFAULT '',
        browser VARCHAR(40) NOT NULL DEFAULT '',
        app_version VARCHAR(20) NOT NULL DEFAULT '',
        ip_address VARCHAR(45) NOT NULL DEFAULT '',
        started_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        page_views INT UNSIGNED NOT NULL DEFAULT 1,
        KEY idx_usage_channel_seen (channel, last_seen_at),
        KEY idx_usage_user (user_id),
        KEY idx_usage_started (started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $has = $conn->query("SHOW COLUMNS FROM usage_visits LIKE 'app_version'"); // tables made before 1.0.9
    if ($has && $has->num_rows === 0) {
        $conn->query("ALTER TABLE usage_visits ADD COLUMN app_version VARCHAR(20) NOT NULL DEFAULT '' AFTER browser");
    }
}

/** What a browser name (User-Agent) says about the device. */
function ul_parse_agent(string $ua): array
{
    $app = str_contains($ua, 'IMSApp/');
    $version = preg_match('/IMSApp\/(\d[\d.]{0,19})/', $ua, $m) ? rtrim($m[1], '.') : '';
    $model = '';
    if (preg_match('/Android(?: ([\d.]+))?(?:; ([^;)]+))?/', $ua, $m)) {
        $os = trim('Android ' . ($m[1] ?? ''));
        $model = trim((string)preg_replace('/\s*Build\/.*$/', '', $m[2] ?? ''));
        // "K" is what Chrome sends instead of the real model; Firefox sends "Mobile" or "Tablet".
        if ($model === 'K') {
            $os = 'Android'; // the version sent with "K" is always 10, not the real one
        }
        if (in_array($model, ['K', 'Mobile', 'Tablet', 'wv'], true)) {
            $model = '';
        }
        $type = $app || str_contains($ua, 'Mobile') ? 'Phone' : 'Tablet';
    } elseif (preg_match('/iPhone|iPad/', $ua, $m)) {
        $os = preg_match('/OS (\d+)[_\d]* like Mac/', $ua, $v) ? 'iOS ' . $v[1] : 'iOS';
        $model = $m[0];
        $type = $m[0] === 'iPad' ? 'Tablet' : 'Phone';
    } else {
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'CrOS') => 'Chromebook',
            str_contains($ua, 'Linux') => 'Linux',
            default => '',
        };
        $type = $os === '' ? '' : 'Computer';
    }
    $browser = match (true) {
        $app => 'Mobile app',
        str_contains($ua, 'Edg') => 'Edge',
        str_contains($ua, 'OPR/') => 'Opera',
        str_contains($ua, 'SamsungBrowser/') => 'Samsung Internet',
        str_contains($ua, 'Firefox/'), str_contains($ua, 'FxiOS/') => 'Firefox',
        str_contains($ua, 'Chrome/'), str_contains($ua, 'CriOS/') => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari',
        default => 'Other',
    };
    $cut = static fn(string $s, int $n): string => mb_substr(mb_scrub($s, 'UTF-8'), 0, $n, 'UTF-8');
    return [
        'channel' => $app ? 'app' : 'web',
        'device_type' => $type,
        'device_model' => $cut($model, 80),
        'os' => $cut($os, 40),
        'browser' => $browser,
        'app_version' => $version,
    ];
}

/** Count this page for the signed-in person. Never the reason a page fails. */
function ul_track(mysqli $conn): void
{
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) {
        return;
    }
    try {
        $a = ul_parse_agent((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $v = $_SESSION['usage_visit'] ?? null;
        if (is_array($v) && (int)$v['user'] === $uid && $v['channel'] === $a['channel']
            && time() - (int)$v['seen'] < UL_VISIT_GAP_MINUTES * 60) {
            $stmt = $conn->prepare('UPDATE usage_visits SET last_seen_at = NOW(), page_views = page_views + 1 WHERE id = ? AND user_id = ?');
            if ($stmt) {
                $id = (int)$v['id'];
                $stmt->bind_param('ii', $id, $uid);
                $stmt->execute();
                $found = $stmt->affected_rows > 0;
                $stmt->close();
                if ($found) {
                    $_SESSION['usage_visit']['seen'] = time();
                    return;
                }
            }
        }
        try {
            $id = ul_start_visit($conn, $uid, $a);
        } catch (Throwable $e) {
            ul_ensure_table($conn); // the table or its newest column is not there yet
            $id = ul_start_visit($conn, $uid, $a);
        }
        $_SESSION['usage_visit'] = ['id' => $id, 'user' => $uid, 'channel' => $a['channel'], 'seen' => time()];
    } catch (Throwable $e) {
        error_log('usage log: ' . $e->getMessage());
    }
}

function ul_start_visit(mysqli $conn, int $uid, array $a): int
{
    $ip = function_exists('ims_client_ip') ? ims_client_ip() : substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $stmt = $conn->prepare('INSERT INTO usage_visits (user_id, channel, device_type, device_model, os, browser, app_version, ip_address, started_at, last_seen_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())');
    if (!$stmt) {
        throw new RuntimeException($conn->error);
    }
    $stmt->bind_param('isssssss', $uid, $a['channel'], $a['device_type'], $a['device_model'], $a['os'], $a['browser'], $a['app_version'], $ip);
    if (!$stmt->execute()) {
        throw new RuntimeException($stmt->error);
    }
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id;
}

/* ---- Reading (Activity Log page) ---------------------------------------- */

function ul_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException($conn->error);
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('usage log query: ' . $e->getMessage());
        return [];
    }
}

function ul_period(mixed $days): int
{
    $days = is_scalar($days) ? (int)$days : 0;
    return isset(UL_PERIODS[$days]) ? $days : 30;
}

/** First moment of a period; "Today" is since midnight. */
function ul_since(int $days): string
{
    return date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
}

/** Totals for 'web' or 'app' since $since; $userId 0 = everyone. */
function ul_totals(mysqli $conn, string $channel, string $since, int $userId = 0): array
{
    $row = ul_rows($conn, "SELECT COUNT(*) AS visits, COUNT(DISTINCT user_id) AS people, COALESCE(SUM(page_views), 0) AS pages,
            COUNT(DISTINCT CASE WHEN last_seen_at >= CURDATE() THEN user_id END) AS today,
            COUNT(DISTINCT CASE WHEN last_seen_at >= DATE_SUB(NOW(), INTERVAL " . UL_ONLINE_MINUTES . " MINUTE) THEN user_id END) AS online,
            COALESCE(SUM(device_type IN ('Phone', 'Tablet')), 0) AS handheld
        FROM usage_visits WHERE channel = ? AND last_seen_at >= ? AND (? = 0 OR user_id = ?)", 'ssii', [$channel, $since, $userId, $userId])[0] ?? [];
    return array_map('intval', $row + ['visits' => 0, 'people' => 0, 'pages' => 0, 'today' => 0, 'online' => 0, 'handheld' => 0]);
}

/** Newest visits first. */
function ul_visits(mysqli $conn, string $channel, string $since, int $userId = 0, int $limit = UL_LIST_LIMIT): array
{
    return ul_rows($conn, 'SELECT v.*, u.full_name, u.username, u.role FROM usage_visits v LEFT JOIN users u ON u.user_id = v.user_id
        WHERE v.channel = ? AND v.last_seen_at >= ? AND (? = 0 OR v.user_id = ?)
        ORDER BY v.last_seen_at DESC, v.id DESC LIMIT ' . $limit, 'ssii', [$channel, $since, $userId, $userId]);
}

/** Phones the app was used on: model, Android version, people, visits. */
function ul_app_models(mysqli $conn, string $since, int $userId = 0): array
{
    return ul_rows($conn, "SELECT device_model, os, COUNT(DISTINCT user_id) AS people, COUNT(*) AS visits, MAX(last_seen_at) AS last_seen
        FROM usage_visits WHERE channel = 'app' AND last_seen_at >= ? AND (? = 0 OR user_id = ?)
        GROUP BY device_model, os ORDER BY people DESC, visits DESC LIMIT 100", 'sii', [$since, $userId, $userId]);
}

/** People by the app version on their newest visit, newest version first. */
function ul_app_versions(mysqli $conn, string $since, int $userId = 0): array
{
    $rows = ul_rows($conn, "SELECT v.app_version, COUNT(*) AS people, MAX(v.last_seen_at) AS last_seen
        FROM usage_visits v JOIN (SELECT MAX(id) AS id FROM usage_visits WHERE channel = 'app' AND last_seen_at >= ? AND (? = 0 OR user_id = ?) GROUP BY user_id) n ON n.id = v.id
        GROUP BY v.app_version", 'sii', [$since, $userId, $userId]);
    usort($rows, static fn(array $a, array $b): int => version_compare((string)$b['app_version'], (string)$a['app_version']));
    return $rows;
}

/** Apps before 1.0.9 always sent 1.0, whatever version they were. */
function ul_version_label(string $version): string
{
    return match ($version) {
        '' => 'Unknown',
        '1.0' => '1.0.8 or older',
        default => $version,
    };
}

/** Phones with fingerprint sign-in or pop-ups turned on now, one row per person and phone. */
function ul_app_phones(mysqli $conn, int $userId = 0): array
{
    $phones = [];
    foreach (['fingerprint' => 'app_device_keys', 'popups' => 'app_notify_tokens'] as $what => $table) {
        $rows = ul_rows($conn, "SELECT k.user_id, k.device_name, MIN(k.created_at) AS added, MAX(COALESCE(k.last_used_at, k.created_at)) AS used,
                u.full_name, u.username
            FROM {$table} k JOIN users u ON u.user_id = k.user_id
            WHERE k.revoked_at IS NULL AND COALESCE(k.last_used_at, k.created_at) >= DATE_SUB(NOW(), INTERVAL 90 DAY) AND (? = 0 OR k.user_id = ?)
            GROUP BY k.user_id, k.device_name, u.full_name, u.username", 'ii', [$userId, $userId]);
        foreach ($rows as $r) {
            $key = $r['user_id'] . '|' . $r['device_name'];
            $p = $phones[$key] ?? $r + ['fingerprint' => false, 'popups' => false];
            $p[$what] = true;
            $p['added'] = min($p['added'], $r['added']);
            $p['used'] = max($p['used'], $r['used']);
            $phones[$key] = $p;
        }
    }
    usort($phones, static fn(array $a, array $b): int => strcmp((string)$b['used'], (string)$a['used']));
    return $phones;
}

/** Sign-ins, sign-outs and failed attempts, newest first. */
function ul_signins(mysqli $conn, string $since, int $userId = 0, int $limit = UL_LIST_LIMIT): array
{
    $in = "'" . implode("','", UL_SIGNIN_ACTIONS) . "'";
    return ul_rows($conn, "SELECT a.user_id, a.action, a.details, a.ip_address, a.created_at, u.full_name, u.username, u.role
        FROM audit_log a LEFT JOIN users u ON u.user_id = a.user_id
        WHERE a.action IN ({$in}) AND a.created_at >= ? AND (? = 0 OR a.user_id = ?)
        ORDER BY a.created_at DESC, a.log_id DESC LIMIT " . $limit, 'sii', [$since, $userId, $userId]);
}

function ul_signin_totals(mysqli $conn, string $since, int $userId = 0): array
{
    $row = ul_rows($conn, "SELECT COALESCE(SUM(action = 'Login'), 0) AS logins,
            COUNT(DISTINCT CASE WHEN action = 'Login' THEN user_id END) AS people,
            COALESCE(SUM(action IN ('Failed Login', 'Failed Verification')), 0) AS failed,
            COALESCE(SUM(action = 'Login' AND details LIKE '%fingerprint on the phone app%'), 0) AS app_fingerprint
        FROM audit_log WHERE action IN ('Login', 'Failed Login', 'Failed Verification') AND created_at >= ? AND (? = 0 OR user_id = ?)",
        'sii', [$since, $userId, $userId])[0] ?? [];
    return array_map('intval', $row + ['logins' => 0, 'people' => 0, 'failed' => 0, 'app_fingerprint' => 0]);
}

/** When visits began to be kept, or null when there are none. */
function ul_first_visit(mysqli $conn): ?string
{
    return ul_rows($conn, 'SELECT MIN(started_at) AS f FROM usage_visits')[0]['f'] ?? null;
}

/** "TECNO BF7, Android 13" or "Computer, Windows". */
function ul_device_label(array $v): string
{
    $name = (string)$v['device_model'] !== '' ? (string)$v['device_model'] : (string)$v['device_type'];
    return implode(', ', array_filter([$name, (string)$v['os']], static fn(string $s): bool => $s !== '')) ?: 'Unknown device';
}

function ul_minutes(array $v): string
{
    $min = (int)round((strtotime((string)$v['last_seen_at']) - strtotime((string)$v['started_at'])) / 60);
    return $min < 1 ? 'Under 1 min' : ($min < 60 ? $min . ' min' : intdiv($min, 60) . ' h ' . ($min % 60) . ' min');
}

function ul_clear_before(mysqli $conn, string $cutoff): int
{
    try {
        $stmt = $conn->prepare('DELETE FROM usage_visits WHERE last_seen_at < ?');
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('s', $cutoff);
        $stmt->execute();
        $n = max(0, (int)$stmt->affected_rows);
        $stmt->close();
        return $n;
    } catch (Throwable $e) {
        error_log('usage log clear: ' . $e->getMessage());
        return 0;
    }
}
