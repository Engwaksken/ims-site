<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Web Push (browser push notifications to staff)
|--------------------------------------------------------------------------
| Standard Web Push with VAPID, no extra library:
|  - Each browser that opts in stores a subscription (push_subscriptions).
|  - wp_push_user() queues the alert text (push_queue) and sends an EMPTY
|    push ("ping") to each of the user's subscriptions, signed with the
|    site's VAPID key (ES256 JWT via openssl). No payload means no payload
|    encryption is needed, and no message text passes through the browser
|    vendor's push service.
|  - The service worker (public/js/push-sw.js) wakes up, fetches the queued
|    text from push-api?action=pending with the staff member's own session,
|    and shows it. Signed out: a generic "something is waiting" alert.
| VAPID keys are generated once and kept in push_vapid. Browsers only allow
| push on HTTPS (or localhost). Failures never break the calling action.
*/

const WP_TTL_SECONDS = 86400;
const WP_PENDING_DAYS = 3;

function wp_b64u(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function wp_ensure_schema(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = (bool)$conn->query("CREATE TABLE IF NOT EXISTS push_subscriptions (
                subscription_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                endpoint VARCHAR(700) NOT NULL,
                endpoint_hash CHAR(64) NOT NULL,
                user_agent VARCHAR(255) NULL,
                created_at DATETIME NOT NULL,
                last_success_at DATETIME NULL,
                UNIQUE KEY uq_push_endpoint (endpoint_hash),
                KEY idx_push_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")
            && (bool)$conn->query("CREATE TABLE IF NOT EXISTS push_queue (
                push_id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                title VARCHAR(190) NOT NULL,
                body VARCHAR(500) NOT NULL,
                url VARCHAR(500) NOT NULL,
                created_at DATETIME NOT NULL,
                delivered_at DATETIME NULL,
                KEY idx_pushq_user (user_id, delivered_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")
            && (bool)$conn->query("CREATE TABLE IF NOT EXISTS push_vapid (
                id TINYINT NOT NULL PRIMARY KEY,
                public_key VARCHAR(120) NOT NULL,
                private_pem TEXT NOT NULL,
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        error_log('[web-push] schema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** The site's VAPID key pair, generated on first use. @return array{public:string, pem:string}|null */
function wp_vapid(mysqli $conn): ?array
{
    static $keys = null;
    if ($keys !== null) {
        return $keys ?: null;
    }
    if (!wp_ensure_schema($conn) || !function_exists('openssl_pkey_new')) {
        $keys = false;
        return null;
    }
    try {
        $res = $conn->query('SELECT public_key, private_pem FROM push_vapid WHERE id = 1');
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            [$key, $cfg] = wp_new_ec_key();
            if (!$key || !openssl_pkey_export($key, $pem, null, $cfg)) {
                error_log('[web-push] could not generate VAPID key: ' . openssl_error_string());
                $keys = false;
                return null;
            }
            $d = openssl_pkey_get_details($key);
            $public = wp_b64u("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT));
            $stmt = $conn->prepare('INSERT IGNORE INTO push_vapid (id, public_key, private_pem, created_at) VALUES (1, ?, ?, NOW())');
            $stmt->bind_param('ss', $public, $pem);
            $stmt->execute();
            $stmt->close();
            // Another request may have won the race: read back what is stored.
            $res = $conn->query('SELECT public_key, private_pem FROM push_vapid WHERE id = 1');
            $row = $res ? $res->fetch_assoc() : null;
        }
        $keys = $row ? ['public' => (string)$row['public_key'], 'pem' => (string)$row['private_pem']] : false;
    } catch (Throwable $e) {
        error_log('[web-push] vapid: ' . $e->getMessage());
        $keys = false;
    }
    return $keys ?: null;
}

/**
 * New P-256 key. Windows PHP builds often have no default openssl.cnf, so
 * retry with the copy shipped next to PHP. @return array{0: OpenSSLAsymmetricKey|false, 1: array}
 */
function wp_new_ec_key(): array
{
    $base = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
    $key = @openssl_pkey_new($base);
    if ($key) {
        return [$key, []];
    }
    $dir = dirname(PHP_BINARY);
    foreach ([getenv('OPENSSL_CONF') ?: '', $dir . '/extras/ssl/openssl.cnf', dirname($dir) . '/php/extras/ssl/openssl.cnf', dirname($dir) . '/apache/conf/openssl.cnf'] as $cnf) {
        if ($cnf !== '' && is_file($cnf) && ($key = @openssl_pkey_new($base + ['config' => $cnf]))) {
            return [$key, ['config' => $cnf]];
        }
    }
    while (openssl_error_string()) {
        // clear the queue
    }
    return [false, []];
}

/** DER ECDSA signature -> raw 64-byte r||s (JWS ES256). */
function wp_der_to_raw(string $der): ?string
{
    $pos = 0;
    if (ord($der[$pos++] ?? "\0") !== 0x30) {
        return null;
    }
    $len = ord($der[$pos++]);
    if ($len & 0x80) {
        $pos += $len & 0x7f;
    }
    $parts = [];
    for ($i = 0; $i < 2; $i++) {
        if (ord($der[$pos++] ?? "\0") !== 0x02) {
            return null;
        }
        $l = ord($der[$pos++]);
        $int = substr($der, $pos, $l);
        $pos += $l;
        $int = ltrim($int, "\0");
        if (strlen($int) > 32) {
            return null;
        }
        $parts[] = str_pad($int, 32, "\0", STR_PAD_LEFT);
    }
    return $parts[0] . $parts[1];
}

/** VAPID JWT for one push service origin. */
function wp_jwt(string $audience, string $pem, string $subject, ?int $now = null): ?string
{
    $now ??= time();
    $head = wp_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $body = wp_b64u(json_encode(['aud' => $audience, 'exp' => $now + 12 * 3600, 'sub' => $subject]));
    $key = openssl_pkey_get_private($pem);
    if (!$key || !openssl_sign($head . '.' . $body, $der, $key, OPENSSL_ALGO_SHA256)) {
        return null;
    }
    $raw = wp_der_to_raw($der);
    return $raw === null ? null : $head . '.' . $body . '.' . wp_b64u($raw);
}

function wp_subject(): string
{
    $email = function_exists('ims_brand_email') ? (string)ims_brand_email() : '';
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'mailto:' . $email;
    }
    $url = defined('APP_URL') ? (string)APP_URL : '';
    return preg_match('#^https?://#', $url) ? rtrim($url, '/') : 'mailto:noreply@localhost';
}

/** Send one empty push. Returns the HTTP status (0 = network error). Tests set $GLOBALS['wp_transport']. */
function wp_ping(string $endpoint, array $vapid): int
{
    $parts = parse_url($endpoint);
    if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
        return 400;
    }
    $audience = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $jwt = wp_jwt($audience, $vapid['pem'], wp_subject());
    if ($jwt === null) {
        return 0;
    }
    $headers = ['TTL: ' . WP_TTL_SECONDS, 'Urgency: high', 'Content-Length: 0', 'Authorization: vapid t=' . $jwt . ', k=' . $vapid['public']];
    $transport = $GLOBALS['wp_transport'] ?? null;
    if (is_callable($transport)) {
        return (int)$transport($endpoint, $headers);
    }
    if (!function_exists('curl_init')) {
        return 0;
    }
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

/**
 * Queue an alert for a user and wake their subscribed browsers. Returns the
 * number of browsers reached. Never throws.
 */
function wp_push_user(mysqli $conn, int $userId, string $title, string $body, string $url): int
{
    if ($userId <= 0) {
        return 0;
    }
    try {
        $vapid = wp_vapid($conn);
        if (!$vapid) {
            return 0;
        }
        $subs = [];
        $stmt = $conn->prepare('SELECT subscription_id, endpoint FROM push_subscriptions WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $subs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (!$subs) {
            return 0;
        }
        $title = mb_substr(trim($title), 0, 190);
        $body = mb_substr(trim($body), 0, 500);
        $url = mb_substr(ltrim(trim($url), '/'), 0, 500);
        $stmt = $conn->prepare('INSERT INTO push_queue (user_id, title, body, url, created_at) VALUES (?, ?, ?, ?, NOW())');
        $stmt->bind_param('isss', $userId, $title, $body, $url);
        $stmt->execute();
        $stmt->close();

        $reached = 0;
        foreach ($subs as $s) {
            $code = wp_ping((string)$s['endpoint'], $vapid);
            $id = (int)$s['subscription_id'];
            if ($code >= 200 && $code < 300) {
                $reached++;
                $conn->query('UPDATE push_subscriptions SET last_success_at = NOW() WHERE subscription_id = ' . $id);
            } elseif (in_array($code, [404, 410], true)) {
                // The browser unsubscribed or the subscription expired.
                $conn->query('DELETE FROM push_subscriptions WHERE subscription_id = ' . $id);
            } else {
                error_log("[web-push] subscription {$id}: HTTP {$code}");
            }
        }
        return $reached;
    } catch (Throwable $e) {
        error_log('[web-push] push: ' . $e->getMessage());
        return 0;
    }
}

/** Store (or move to this user) a browser subscription. */
function wp_subscribe(mysqli $conn, int $userId, string $endpoint, string $userAgent = ''): bool|string
{
    $endpoint = trim($endpoint);
    $p = parse_url($endpoint);
    if ($userId <= 0 || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || strlen($endpoint) > 700) {
        return 'Invalid subscription.';
    }
    if (!wp_ensure_schema($conn)) {
        return 'Push tables are unavailable.';
    }
    $hash = hash('sha256', $endpoint);
    $ua = mb_substr($userAgent, 0, 255);
    $stmt = $conn->prepare('INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, user_agent, created_at) VALUES (?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), user_agent = VALUES(user_agent)');
    $stmt->bind_param('isss', $userId, $endpoint, $hash, $ua);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok ? true : 'Could not save the subscription.';
}

function wp_unsubscribe(mysqli $conn, int $userId, string $endpoint): void
{
    if (!wp_ensure_schema($conn)) {
        return;
    }
    $hash = hash('sha256', trim($endpoint));
    $stmt = $conn->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?');
    $stmt->bind_param('si', $hash, $userId);
    $stmt->execute();
    $stmt->close();
}

function wp_subscription_count(mysqli $conn, int $userId): int
{
    if (!wp_ensure_schema($conn)) {
        return 0;
    }
    $stmt = $conn->prepare('SELECT COUNT(*) n FROM push_subscriptions WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
    return $n;
}

/** Undelivered alerts for the signed-in user (marked delivered); url is relative to the site root. @return list<array{title:string, body:string, url:string}> */
function wp_take_pending(mysqli $conn, int $userId): array
{
    if ($userId <= 0 || !wp_ensure_schema($conn)) {
        return [];
    }
    $days = WP_PENDING_DAYS;
    $stmt = $conn->prepare("SELECT push_id, title, body, url FROM push_queue
        WHERE user_id = ? AND delivered_at IS NULL AND created_at >= NOW() - INTERVAL {$days} DAY ORDER BY push_id LIMIT 5");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if ($rows) {
        $ids = implode(',', array_map(static fn($r) => (int)$r['push_id'], $rows));
        $conn->query("UPDATE push_queue SET delivered_at = NOW() WHERE push_id IN ({$ids})");
    }
    return array_map(static fn($r) => ['title' => (string)$r['title'], 'body' => (string)$r['body'], 'url' => ltrim((string)$r['url'], '/')], $rows);
}
