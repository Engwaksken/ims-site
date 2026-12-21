<?php
declare(strict_types=1);

/*
| Fingerprint sign-in on computers (passkeys / WebAuthn): Windows Hello, Touch ID, or a
| phone/laptop browser with a fingerprint or face unlock. Endpoint: legacy/passkey.php.
|
| Set up from My Profile > Fingerprint while signed in; used from the login page. The device
| keeps the private key and only unlocks it with the person's fingerprint (or face / PIN),
| so it counts as both factors and replaces password + email code, like the phone app.
| Same rules as the app keys (app-device-keys.php): a password change, a deactivated account
| or 90 days unused turns a computer off, and people can turn computers off on My Profile.
|
| Signatures are checked here with OpenSSL (ES256 and RS256), so no extra library is needed.
| Attestation is not checked (it only says which make of device it is).
*/

require_once __DIR__ . '/app-device-keys.php'; // appdev_password_tag, APPDEV_IDLE_DAYS, APPDEV_MAX_KEYS

const PK_CHALLENGE_TTL = 300;
const PK_MAX = 10;

function pk_ensure_table(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = (bool)$conn->query("CREATE TABLE IF NOT EXISTS web_passkeys (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            credential_id VARCHAR(255) NOT NULL,
            user_handle CHAR(32) NOT NULL,
            public_key TEXT NOT NULL,
            alg INT NOT NULL,
            sign_count INT UNSIGNED NOT NULL DEFAULT 0,
            password_tag CHAR(64) NOT NULL,
            device_name VARCHAR(100) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL,
            revoked_at DATETIME NULL,
            UNIQUE KEY uq_web_passkey_cred (credential_id),
            KEY idx_web_passkey_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('web_passkeys table: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

function pk_b64u_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function pk_b64u_decode(string $s): ?string
{
    if (!preg_match('/\A[A-Za-z0-9_-]*\z/', $s)) {
        return null;
    }
    $bin = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $bin === false ? null : $bin;
}

/** The site's WebAuthn RP ID: this request's host name, without port. */
function pk_rp_id(): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    $host = preg_replace('/:\d+\z/', '', $host) ?? '';
    return preg_match('/\A[a-z0-9.-]+\z/', $host) ? $host : '';
}

/** The browser's origin must be this site: https, or http only on localhost (testing). */
function pk_origin_ok(string $origin, string $rpId): bool
{
    $p = parse_url($origin);
    if (!is_array($p) || strtolower((string)($p['host'] ?? '')) !== $rpId || isset($p['path']) && $p['path'] !== '') {
        return false;
    }
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    return $scheme === 'https' || ($scheme === 'http' && $rpId === 'localhost');
}

/** Short device label from the browser, e.g. "Windows - Chrome". */
function pk_device_name(string $ua): string
{
    $os = match (true) {
        str_contains($ua, 'Windows') => 'Windows',
        str_contains($ua, 'iPhone') => 'iPhone',
        str_contains($ua, 'iPad') => 'iPad',
        str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
        str_contains($ua, 'Android') => 'Android',
        str_contains($ua, 'CrOS') => 'Chromebook',
        str_contains($ua, 'Linux') => 'Linux',
        default => 'Computer',
    };
    $browser = match (true) {
        str_contains($ua, 'Edg/') => 'Edge',
        str_contains($ua, 'OPR/') => 'Opera',
        str_contains($ua, 'Firefox/') => 'Firefox',
        str_contains($ua, 'Chrome/') => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari',
        default => 'browser',
    };
    return $os . ' - ' . $browser;
}

// ---- CBOR (only what WebAuthn uses) -------------------------------------------

/** Decode one CBOR item at $pos (moved past it). Throws on bad input. */
function pk_cbor(string $d, int &$pos, int $depth = 0): mixed
{
    if ($depth > 16 || $pos >= strlen($d)) {
        throw new RuntimeException('cbor: truncated');
    }
    $b = ord($d[$pos++]);
    $major = $b >> 5;
    $info = $b & 31;
    if ($major === 7) {
        return match ($info) {
            20 => false, 21 => true, 22, 23 => null,
            default => throw new RuntimeException('cbor: unsupported simple value'),
        };
    }
    if ($info < 24) {
        $len = $info;
    } elseif ($info <= 27) {
        $n = 1 << ($info - 24);
        if ($pos + $n > strlen($d)) {
            throw new RuntimeException('cbor: truncated');
        }
        $len = 0;
        for ($i = 0; $i < $n; $i++) {
            $len = ($len << 8) | ord($d[$pos++]);
        }
        if ($len < 0) {
            throw new RuntimeException('cbor: number too large');
        }
    } else {
        throw new RuntimeException('cbor: indefinite length not supported');
    }
    switch ($major) {
        case 0:
            return $len;
        case 1:
            return -1 - $len;
        case 2:
        case 3:
            if ($pos + $len > strlen($d)) {
                throw new RuntimeException('cbor: truncated');
            }
            $s = substr($d, $pos, $len);
            $pos += $len;
            return $s;
        case 4:
            if ($len > 1000) {
                throw new RuntimeException('cbor: too long');
            }
            $a = [];
            for ($i = 0; $i < $len; $i++) {
                $a[] = pk_cbor($d, $pos, $depth + 1);
            }
            return $a;
        case 5:
            if ($len > 1000) {
                throw new RuntimeException('cbor: too long');
            }
            $m = [];
            for ($i = 0; $i < $len; $i++) {
                $k = pk_cbor($d, $pos, $depth + 1);
                if (!is_int($k) && !is_string($k)) {
                    throw new RuntimeException('cbor: bad map key');
                }
                $m[$k] = pk_cbor($d, $pos, $depth + 1);
            }
            return $m;
        default:
            throw new RuntimeException('cbor: unsupported type');
    }
}

function pk_der_len(int $n): string
{
    if ($n < 128) {
        return chr($n);
    }
    $s = '';
    while ($n > 0) {
        $s = chr($n & 255) . $s;
        $n >>= 8;
    }
    return chr(0x80 | strlen($s)) . $s;
}

function pk_der(int $tag, string $body): string
{
    return chr($tag) . pk_der_len(strlen($body)) . $body;
}

/** COSE public key => [PEM, alg]. ES256 (P-256) and RS256 only. */
function pk_cose_to_pem(array $k): array
{
    $alg = $k[3] ?? null;
    if (($k[1] ?? null) === 2 && $alg === -7 && ($k[-1] ?? null) === 1
        && is_string($k[-2] ?? null) && strlen($k[-2]) === 32 && is_string($k[-3] ?? null) && strlen($k[-3]) === 32) {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $k[-2] . $k[-3];
    } elseif (($k[1] ?? null) === 3 && $alg === -257 && is_string($k[-1] ?? null) && is_string($k[-2] ?? null)
        && strlen($k[-1]) >= 256) {
        $int = static fn(string $v): string => pk_der(0x02, (ord($v[0]) & 0x80) ? "\x00" . $v : $v);
        $rsa = pk_der(0x30, $int($k[-1]) . $int($k[-2]));
        $der = pk_der(0x30, pk_der(0x30, hex2bin('06092a864886f70d0101010500')) . pk_der(0x03, "\x00" . $rsa));
    } else {
        throw new RuntimeException('Only fingerprint keys of type ES256 or RS256 are supported.');
    }
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    if (openssl_pkey_get_public($pem) === false) {
        throw new RuntimeException('The device sent an unreadable key.');
    }
    return [$pem, (int)$alg];
}

/** Parse authenticator data: [rpIdHash, flags, signCount, credentialId|null, coseKey|null]. */
function pk_auth_data(string $ad, bool $withCredential): array
{
    if (strlen($ad) < 37) {
        throw new RuntimeException('Bad authenticator data.');
    }
    $rpHash = substr($ad, 0, 32);
    $flags = ord($ad[32]);
    $count = unpack('N', substr($ad, 33, 4))[1];
    $credId = null;
    $key = null;
    if ($withCredential) {
        if (!($flags & 0x40) || strlen($ad) < 55) {
            throw new RuntimeException('The device did not send a key.');
        }
        $len = unpack('n', substr($ad, 53, 2))[1];
        $credId = substr($ad, 55, $len);
        if (strlen($credId) !== $len || $len < 16) {
            throw new RuntimeException('Bad credential id.');
        }
        $pos = 55 + $len;
        $key = pk_cbor($ad, $pos);
        if (!is_array($key)) {
            throw new RuntimeException('Bad key.');
        }
    }
    return [$rpHash, $flags, (int)$count, $credId, $key];
}

/** Check clientDataJSON; returns it decoded. */
function pk_client_data(string $json, string $type, string $challenge, string $rpId): array
{
    $c = json_decode($json, true);
    if (!is_array($c) || ($c['type'] ?? '') !== $type) {
        throw new RuntimeException('Wrong request type.');
    }
    if (!hash_equals($challenge, (string)($c['challenge'] ?? ''))) {
        throw new RuntimeException('This request expired. Please try again.');
    }
    if (!pk_origin_ok((string)($c['origin'] ?? ''), $rpId) || !empty($c['crossOrigin'])) {
        throw new RuntimeException('This request came from another site.');
    }
    return $c;
}

/** New one-time challenge for $purpose ('reg' or 'login'), stored in the session. */
function pk_new_challenge(string $purpose): string
{
    $c = pk_b64u_encode(random_bytes(32));
    $_SESSION['pk_' . $purpose] = ['c' => $c, 't' => time()];
    return $c;
}

/** Take (and forget) the session challenge; '' when missing or expired. */
function pk_take_challenge(string $purpose): string
{
    $s = $_SESSION['pk_' . $purpose] ?? null;
    unset($_SESSION['pk_' . $purpose]);
    if (!is_array($s) || time() - (int)($s['t'] ?? 0) > PK_CHALLENGE_TTL) {
        return '';
    }
    return (string)($s['c'] ?? '');
}

// ---- Setting up a computer ------------------------------------------------------

function pk_user_handle(mysqli $conn, int $userId): string
{
    $stmt = $conn->prepare('SELECT user_handle FROM web_passkeys WHERE user_id = ? ORDER BY id LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $h = (string)($stmt->get_result()->fetch_column() ?? '');
    $stmt->close();
    return $h !== '' ? $h : bin2hex(random_bytes(16));
}

/** Options for navigator.credentials.create() (binary values base64url-encoded). */
function pk_register_options(mysqli $conn, int $userId, string $userName, string $displayName, string $siteName): array
{
    pk_ensure_table($conn);
    $exclude = [];
    foreach (pk_list($conn, $userId) as $r) {
        $exclude[] = ['type' => 'public-key', 'id' => $r['credential_id']];
    }
    $handle = pk_user_handle($conn, $userId);
    $challenge = pk_new_challenge('reg');
    // Saved with this exact handle (a person's first computer gets a new one here).
    $_SESSION['pk_reg']['h'] = $handle;
    $_SESSION['pk_reg']['u'] = $userId;
    return [
        'challenge' => $challenge,
        'rp' => ['id' => pk_rp_id(), 'name' => $siteName],
        'user' => ['id' => pk_b64u_encode($handle), 'name' => $userName, 'displayName' => $displayName],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => ['authenticatorAttachment' => 'platform', 'residentKey' => 'required',
            'requireResidentKey' => true, 'userVerification' => 'required'],
        'attestation' => 'none',
        'timeout' => PK_CHALLENGE_TTL * 1000,
        'excludeCredentials' => $exclude,
    ];
}

/** Check the browser's answer and save the computer. Throws RuntimeException with a message for people. */
function pk_register(mysqli $conn, int $userId, array $in, string $userAgent): void
{
    $started = $_SESSION['pk_reg'] ?? [];
    $handle = (string)($started['h'] ?? '');
    $challenge = pk_take_challenge('reg');
    if ($challenge === '' || (int)($started['u'] ?? 0) !== $userId || !preg_match('/\A[a-f0-9]{32}\z/', $handle)) {
        throw new RuntimeException('This request expired. Please try again.');
    }
    $rpId = pk_rp_id();
    $rawId = pk_b64u_decode((string)($in['id'] ?? ''));
    $clientJson = pk_b64u_decode((string)($in['clientDataJSON'] ?? ''));
    $attObj = pk_b64u_decode((string)($in['attestationObject'] ?? ''));
    if ($rawId === null || $clientJson === null || $attObj === null || $rawId === '') {
        throw new RuntimeException('The browser sent an incomplete answer.');
    }
    pk_client_data($clientJson, 'webauthn.create', $challenge, $rpId);
    $pos = 0;
    $att = pk_cbor($attObj, $pos);
    if (!is_array($att) || !is_string($att['authData'] ?? null)) {
        throw new RuntimeException('The browser sent an unreadable answer.');
    }
    [$rpHash, $flags, $count, $credId, $cose] = pk_auth_data($att['authData'], true);
    if (!hash_equals(hash('sha256', $rpId, true), $rpHash)) {
        throw new RuntimeException('The key was made for another site.');
    }
    if (!($flags & 0x01) || !($flags & 0x04)) {
        throw new RuntimeException('The fingerprint (or face / PIN) was not checked. Please try again.');
    }
    if (!hash_equals($credId, $rawId)) {
        throw new RuntimeException('The browser sent mismatched ids.');
    }
    [$pem, $alg] = pk_cose_to_pem($cose);

    $stmt = $conn->prepare('SELECT password_hash FROM users WHERE user_id = ? AND is_active = 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $hash = (string)($stmt->get_result()->fetch_column() ?? '');
    $stmt->close();
    if ($hash === '') {
        throw new RuntimeException('Your account is not active.');
    }
    if (count(pk_list($conn, $userId)) >= PK_MAX) {
        throw new RuntimeException('You already have ' . PK_MAX . ' computers set up. Turn one off first.');
    }
    $cid = pk_b64u_encode($credId);
    $tag = appdev_password_tag($hash);
    $name = pk_device_name($userAgent);
    $stmt = $conn->prepare('INSERT INTO web_passkeys (user_id, credential_id, user_handle, public_key, alg, sign_count, password_tag, device_name)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('isssiiss', $userId, $cid, $handle, $pem, $alg, $count, $tag, $name);
    try {
        $ok = $stmt->execute();
    } catch (mysqli_sql_exception $e) {
        $ok = false;
    } finally {
        $stmt->close();
    }
    if (!$ok) {
        throw new RuntimeException('This computer is already set up.');
    }
}

// ---- Signing in -----------------------------------------------------------------

function pk_login_options(): array
{
    return [
        'challenge' => pk_new_challenge('login'),
        'rpId' => pk_rp_id(),
        'userVerification' => 'required',
        'timeout' => PK_CHALLENGE_TTL * 1000,
        'allowCredentials' => [],
    ];
}

/** Check a sign-in; returns the user row (user_id, username, full_name, role). Throws RuntimeException. */
function pk_login(mysqli $conn, array $in): array
{
    $challenge = pk_take_challenge('login');
    if ($challenge === '' || !pk_ensure_table($conn)) {
        throw new RuntimeException('This sign-in expired. Please try again.');
    }
    $rpId = pk_rp_id();
    $cid = (string)($in['id'] ?? '');
    $clientJson = pk_b64u_decode((string)($in['clientDataJSON'] ?? ''));
    $authData = pk_b64u_decode((string)($in['authenticatorData'] ?? ''));
    $sig = pk_b64u_decode((string)($in['signature'] ?? ''));
    $handle = pk_b64u_decode((string)($in['userHandle'] ?? ''));
    if (pk_b64u_decode($cid) === null || $clientJson === null || $authData === null || $sig === null || $sig === '') {
        throw new RuntimeException('The browser sent an incomplete answer.');
    }
    $stmt = $conn->prepare('SELECT p.id, p.user_id, p.user_handle, p.public_key, p.alg, p.sign_count, p.password_tag, p.created_at, p.last_used_at,
            u.username, u.full_name, u.role, u.password_hash, u.is_active
        FROM web_passkeys p JOIN users u ON u.user_id = p.user_id WHERE p.credential_id = ? AND p.revoked_at IS NULL LIMIT 1');
    $stmt->bind_param('s', $cid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        throw new RuntimeException('Fingerprint sign-in is not set up for this computer any more. Sign in with your password, then set it up again on My Profile.');
    }
    pk_client_data($clientJson, 'webauthn.get', $challenge, $rpId);
    [$rpHash, $flags, $count] = pk_auth_data($authData, false);
    if (!hash_equals(hash('sha256', $rpId, true), $rpHash) || !($flags & 0x01) || !($flags & 0x04)) {
        throw new RuntimeException('The fingerprint was not checked. Please try again.');
    }
    if ($handle !== null && $handle !== '' && !hash_equals((string)$row['user_handle'], $handle)) {
        throw new RuntimeException('This fingerprint key belongs to someone else.');
    }
    if (openssl_verify($authData . hash('sha256', $clientJson, true), $sig, (string)$row['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('The fingerprint signature did not match.');
    }
    $stored = (int)$row['sign_count'];
    if (($count !== 0 || $stored !== 0) && $count <= $stored) {
        // A copied key: the device's counter went backwards. Turn it off to be safe.
        $conn->query('UPDATE web_passkeys SET revoked_at = NOW() WHERE id = ' . (int)$row['id']);
        throw new RuntimeException('This fingerprint key looks copied and has been turned off. Sign in with your password.');
    }
    $lastUse = strtotime((string)($row['last_used_at'] ?? $row['created_at'] ?? '')) ?: 0;
    $stale = $lastUse > 0 && $lastUse < time() - APPDEV_IDLE_DAYS * 86400;
    if ((int)$row['is_active'] !== 1 || $stale
        || !hash_equals((string)$row['password_tag'], appdev_password_tag((string)$row['password_hash']))) {
        $conn->query('UPDATE web_passkeys SET revoked_at = NOW() WHERE id = ' . (int)$row['id']);
        throw new RuntimeException('Fingerprint sign-in was turned off for this computer (password changed or not used for a long time). Sign in with your password, then set it up again.');
    }
    $stmt = $conn->prepare('UPDATE web_passkeys SET sign_count = ?, last_used_at = NOW() WHERE id = ?');
    $id = (int)$row['id'];
    $stmt->bind_param('ii', $count, $id);
    $stmt->execute();
    $stmt->close();
    return $row;
}

// ---- My Profile -----------------------------------------------------------------

function pk_list(mysqli $conn, int $userId): array
{
    if ($userId <= 0 || !pk_ensure_table($conn)) {
        return [];
    }
    $stmt = $conn->prepare('SELECT id, credential_id, device_name, created_at, last_used_at FROM web_passkeys
        WHERE user_id = ? AND revoked_at IS NULL ORDER BY COALESCE(last_used_at, created_at) DESC');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Turn off one computer (id) or all ($id = 0); returns how many. */
function pk_revoke(mysqli $conn, int $userId, int $id): int
{
    if (!pk_ensure_table($conn)) {
        return 0;
    }
    if ($id > 0) {
        $stmt = $conn->prepare('UPDATE web_passkeys SET revoked_at = NOW() WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
        $stmt->bind_param('ii', $id, $userId);
    } else {
        $stmt = $conn->prepare('UPDATE web_passkeys SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL');
        $stmt->bind_param('i', $userId);
    }
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n;
}
