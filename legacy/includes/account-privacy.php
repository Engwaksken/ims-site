<?php
declare(strict_types=1);

/*
| Privacy policy and terms of service pages, and "Delete my account".
|   - /privacy-policy, /terms-of-service   public pages; text written on Settings > Privacy & Terms
|                      (admin roles)
|   - /delete-account   anyone signed in closes their own account (password asked)
|   - Settings > Privacy & Terms > Account deletion requests (Super Admin): erase or restore
| Closing switches the account off at once, which also ends every session, phone fingerprint
| key and passkey. Erasing blanks the personal details on the users row instead of deleting
| it: vouchers, approvals, HR and programme records point to that row.
| Google Play asks for the privacy policy and delete account addresses.
*/

const APV_ERASE_DAYS = 30;
const APV_MAX_POLICY = 60000;

/** page_key => [title, address] of the public pages admins write themselves. */
const APV_PAGES = [
    'privacy_policy' => ['Privacy Policy', 'privacy-policy'],
    'terms_of_service' => ['Terms of Service', 'terms-of-service'],
];

function apv_ensure_tables(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = (bool)$conn->query("CREATE TABLE IF NOT EXISTS site_pages (
                page_key VARCHAR(50) NOT NULL PRIMARY KEY,
                body MEDIUMTEXT NOT NULL,
                is_published TINYINT(1) NOT NULL DEFAULT 0,
                updated_by INT NULL,
                updated_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")
            && (bool)$conn->query("CREATE TABLE IF NOT EXISTS account_deletion_requests (
                request_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                reason VARCHAR(500) NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'Pending',
                requested_at DATETIME NOT NULL,
                decided_by INT NULL,
                decided_at DATETIME NULL,
                KEY idx_adr_status (status, requested_at),
                KEY idx_adr_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('account-privacy tables: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/* ---- Privacy policy and terms of service --------------------------------- */

/** ['body' => text, 'published' => bool, 'updated_at' => ?string]; the starter draft when nothing is saved. */
function apv_page(mysqli $conn, string $key): array
{
    if (apv_ensure_tables($conn)) {
        $stmt = $conn->prepare('SELECT body, is_published, updated_at FROM site_pages WHERE page_key = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            return ['body' => (string)$row['body'], 'published' => (int)$row['is_published'] === 1, 'updated_at' => (string)$row['updated_at']];
        }
    }
    $brand = function_exists('ims_brand') ? (string)(ims_brand()['name'] ?? '') : '';
    $brand = $brand !== '' ? $brand : 'our organisation';
    $starter = $key === 'terms_of_service' ? apv_starter_terms($brand) : apv_starter_policy($brand);
    return ['body' => $starter, 'published' => false, 'updated_at' => null];
}

/** Message for the admin when the text cannot be saved, else null. */
function apv_page_error(string $body, bool $publish): ?string
{
    if (trim($body) === '') {
        return 'The text cannot be empty.';
    }
    if (strlen($body) > APV_MAX_POLICY) {
        return 'The text is too long.';
    }
    if ($publish && preg_match('/\[[^\]\r\n]{2,80}\]/u', $body, $m)) {
        return 'Fill in ' . $m[0] . ' before publishing, or save it as a draft.';
    }
    return null;
}

function apv_save_page(mysqli $conn, string $key, string $body, bool $publish, int $userId): void
{
    if (!apv_ensure_tables($conn)) {
        throw new RuntimeException('site_pages table is not available');
    }
    $body = str_replace(["\r\n", "\r"], "\n", trim($body));
    $published = $publish ? 1 : 0;
    $now = date('Y-m-d H:i:s');
    $stmt = $conn->prepare("INSERT INTO site_pages (page_key, body, is_published, updated_by, updated_at)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE body = VALUES(body), is_published = VALUES(is_published),
            updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)");
    $stmt->bind_param('ssiis', $key, $body, $published, $userId, $now);
    $stmt->execute();
    $stmt->close();
}

/** Plain text to HTML: "## " heading, "- " list item, blank line = new paragraph, links made clickable. */
function apv_render(string $text): string
{
    $inline = static function (string $line): string {
        $safe = htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return (string)preg_replace_callback(
            '~\bhttps?://[^\s<]+|[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}~iu',
            static function (array $m): string {
                $link = rtrim($m[0], '.,;:)');
                $rest = substr($m[0], strlen($link));
                $href = stripos($link, 'http') === 0 ? $link : 'mailto:' . $link;
                return '<a href="' . $href . '">' . $link . '</a>' . $rest;
            },
            $safe
        );
    };
    $html = '';
    $para = [];
    $list = [];
    $flush = static function () use (&$html, &$para, &$list): void {
        if ($para) {
            $html .= '<p>' . implode('<br>', $para) . "</p>\n";
        }
        if ($list) {
            $html .= '<ul><li>' . implode('</li><li>', $list) . "</li></ul>\n";
        }
        $para = $list = [];
    };
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            $flush();
        } elseif (preg_match('/\A#{1,3}\s+(.+)\z/u', $line, $m)) {
            $flush();
            $html .= '<h2>' . $inline($m[1]) . "</h2>\n";
        } elseif (preg_match('/\A[-*•]\s+(.+)\z/u', $line, $m)) {
            if ($para) {
                $flush();
            }
            $list[] = $inline($m[1]);
        } else {
            if ($list) {
                $flush();
            }
            $para[] = $inline($line);
        }
    }
    $flush();
    return $html;
}

/** Starting point for the admin; [brackets] must be filled in before it can be published. */
function apv_starter_policy(string $org): string
{
    $days = APV_ERASE_DAYS;
    return <<<TXT
This policy explains what personal information {$org} collects in its information management system (the website and the Hive IMS mobile app), why we collect it, and the choices you have.

## Who we are
{$org}, [postal or street address]. For questions about your information, contact [privacy contact email].

## Information we collect
- Account details: your name, username, email address, phone number and, where given, gender.
- Applications and programme records: the answers, documents and photos you send us, and your attendance at events and trainings.
- Staff and member records: HR, leave, performance, payment and request records, for people who work with us or use our hub.
- Signatures you draw or upload when you sign a form.
- Technical records: sign-in times, IP address, device name and actions taken in the system, kept for security.

## The mobile app
- Fingerprint sign-in is checked by your phone. Your fingerprint never leaves the phone and we never receive it.
- Photos and files are only sent when you choose them for a form.
- Notifications are only sent if you turn them on.

## Why we use it
- To run our programmes, events, hub and workplace.
- To review applications and tell you the result.
- To meet our legal, financial and donor reporting duties.
- To keep accounts and the system secure.

## Who we share it with
We do not sell your information. It is seen by staff who need it for their work, by reviewers of applications, by service providers that host the system or send email for us, and by partners, donors or authorities where a programme or the law requires it.
[List any other services that receive personal information, such as Google Workspace or AI review tools]

## How long we keep it
[How long you keep applications, HR, finance and attendance records]

## Deleting your account
You can delete your account at any time in the app or website: My Profile > Account Status > Delete my account, or go to the "Delete account" link on the sign-in page. Your account closes at once and your account details are erased within {$days} days. Some records, such as payments, approvals, signed documents and programme records, are kept where we need them for legal, financial or reporting reasons.

## Your rights
You can ask us for a copy of your information, ask us to correct or delete it, or object to how we use it. Write to [privacy contact email].

## Changes
We will update this page when our practices change. The date of the last update is shown at the top.
TXT;
}

/** Starting point for the terms of service; same [bracket] rule. */
function apv_starter_terms(string $org): string
{
    return <<<TXT
These terms apply when you use the {$org} information management system: the website and the Hive IMS mobile app. By using it you agree to them. If you do not agree, please do not use it.

## Who can use it
- You need an account to use most of the system. Some pages, such as application and event forms, can be used without one.
- Give correct information and keep it up to date.
- [Minimum age, and what applies to people under 18]

## Your account
- Keep your password and sign-in codes to yourself. Do not let anyone else use your account.
- Only turn on fingerprint sign-in on a device that is yours.
- Tell us straight away if you think someone else has used your account.

## Using the system properly
You must not:
- look at, copy or share information you are not allowed to see;
- upload anything unlawful, harmful, false or misleading, or that belongs to someone else without their permission;
- try to break, overload or get around the security of the system;
- use the system for anything other than its purpose.

If your work gives you access to other people's information, use it only for that work and keep it confidential.

## What you send us
Applications, reports, documents and other content you send stay yours. You allow us to store, review and use them to run our programmes, workplace and hub, and for the reporting described in our privacy policy.

## Applications and requests
Sending an application or request does not mean it will be accepted. Decisions follow the rules of each programme or process.

## Electronic signatures
When you sign a document in the system, you confirm that the signature is yours and that you agree to what you are signing.

## Privacy
Our privacy policy explains how we handle personal information. You can find it through the "Privacy policy" link on the sign-in page.

## Availability
We work to keep the system running, but it may be unavailable at times for maintenance or reasons we do not control. Keep your own copies of important documents. The system links to other websites and apps, which have their own terms.

## Closing accounts
You can delete your account at any time from My Profile > Account Status. We may suspend or close an account that breaks these terms or is no longer needed.

## Responsibility
[Limits of the organisation's responsibility, checked by a legal adviser]

## Law
These terms follow the laws of [country].

## Changes and contact
We may update these terms. The date of the last update is shown at the top. Questions: [contact email].
TXT;
}

/* ---- Account deletion ---------------------------------------------------- */

/** Ids of the active Super Admins (Administrator, or a role added on top of it). */
function apv_super_admin_ids(mysqli $conn): array
{
    $ids = [];
    $res = $conn->query('SELECT user_id, role FROM users WHERE is_active = 1');
    while ($res && ($row = $res->fetch_assoc())) {
        $role = (string)$row['role'];
        if ($role === 'Administrator' || (function_exists('ims_effective_role') && ims_effective_role($conn, $role) === 'Administrator')) {
            $ids[] = (int)$row['user_id'];
        }
    }
    return $ids;
}

/** Close the account of $userId. Returns an error message, or null when it is closed. */
function apv_close_account(mysqli $conn, int $userId, string $password, string $reason): ?string
{
    if (!apv_ensure_tables($conn)) {
        return 'Your account could not be closed right now. Please try again later.';
    }
    $stmt = $conn->prepare('SELECT password_hash, is_active FROM users WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user || (int)$user['is_active'] !== 1) {
        return 'This account is not active.';
    }
    $limitKey = 'accdel:' . $userId;
    if (ims_rate_limit_too_many($limitKey, 5, 900)) {
        return 'Too many wrong passwords. Please wait 15 minutes and try again.';
    }
    if (!password_verify($password, (string)$user['password_hash'])) {
        ims_rate_limit_hit($limitKey, 900);
        return 'The password is not correct.';
    }
    if (apv_super_admin_ids($conn) === [$userId]) {
        return 'You are the only Super Admin. Give another person that role first, so the system still has an administrator.';
    }

    $reason = mb_substr(trim($reason), 0, 500);
    $now = date('Y-m-d H:i:s');
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("UPDATE account_deletion_requests SET status = 'Restored', decided_at = ? WHERE user_id = ? AND status = 'Pending'");
        $stmt->bind_param('si', $now, $userId); // an older request the admin undid from the Users page
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare("INSERT INTO account_deletion_requests (user_id, reason, requested_at) VALUES (?, NULLIF(?, ''), ?)");
        $stmt->bind_param('iss', $userId, $reason, $now);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare('UPDATE users SET is_active = 0 WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('account close failed: ' . $e->getMessage());
        return 'Your account could not be closed right now. Please try again later.';
    }
    return null;
}

/** Requests waiting for a Super Admin, oldest first. */
function apv_pending(mysqli $conn): array
{
    if (!apv_ensure_tables($conn)) {
        return [];
    }
    $res = $conn->query("SELECT r.request_id, r.user_id, r.reason, r.requested_at, u.full_name, u.username, u.email, u.role, u.is_active
        FROM account_deletion_requests r JOIN users u ON u.user_id = r.user_id
        WHERE r.status = 'Pending' ORDER BY r.requested_at, r.request_id");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

/**
 * Erase or restore the account of a pending request. Returns ['user_id', 'email', 'name'] as they
 * were before, or null when the request is no longer waiting.
 */
function apv_decide(mysqli $conn, int $requestId, bool $erase, int $adminId): ?array
{
    if (!apv_ensure_tables($conn)) {
        throw new RuntimeException('account_deletion_requests table is not available');
    }
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT r.user_id, u.full_name, u.email, u.is_active
            FROM account_deletion_requests r JOIN users u ON u.user_id = r.user_id
            WHERE r.request_id = ? AND r.status = 'Pending' FOR UPDATE");
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        // Switched back on from the Users page: the person is using it again, never erase it.
        if (!$row || ($erase && (int)$row['is_active'] === 1)) {
            $conn->rollback();
            return null;
        }
        $userId = (int)$row['user_id'];
        if ($erase) {
            apv_erase_user($conn, $userId);
        } else {
            $stmt = $conn->prepare('UPDATE users SET is_active = 1 WHERE user_id = ?');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
        }
        $status = $erase ? 'Erased' : 'Restored';
        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare('UPDATE account_deletion_requests SET status = ?, decided_by = ?, decided_at = ?, reason = IF(?, NULL, reason) WHERE request_id = ?');
        $eraseFlag = $erase ? 1 : 0;
        $stmt->bind_param('sisii', $status, $adminId, $now, $eraseFlag, $requestId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return ['user_id' => $userId, 'email' => (string)$row['email'], 'name' => (string)$row['full_name']];
}

function apv_table_exists(mysqli $conn, string $table): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $found;
}

/** Blank the personal details of a closed account and drop its sign-in keys and notifications. */
function apv_erase_user(mysqli $conn, int $userId): void
{
    $gender = $conn->query("SHOW COLUMNS FROM users LIKE 'gender'")->num_rows > 0 ? ', gender = NULL' : '';
    $dob = $conn->query("SHOW COLUMNS FROM users LIKE 'date_of_birth'")->num_rows > 0 ? ', date_of_birth = NULL' : '';
    // Their participant record may still hold this address: no more birthday or holiday emails to it.
    if (apv_table_exists($conn, 'greeting_optouts')) {
        $stmt = $conn->prepare("INSERT INTO greeting_optouts (email_hash, email, created_at)
            SELECT SHA2(LOWER(TRIM(email)), 256), NULL, NOW() FROM users WHERE user_id = ? AND is_active = 0
            ON DUPLICATE KEY UPDATE email = NULL");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }
    $name = 'Deleted user #' . $userId;
    $username = 'deleted-' . $userId;
    $email = 'deleted-' . $userId . '@deleted.invalid';
    $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    $stmt = $conn->prepare("UPDATE users SET full_name = ?, username = ?, email = ?, phone = NULL, password_hash = ?{$gender}{$dob} WHERE user_id = ? AND is_active = 0");
    $stmt->bind_param('ssssi', $name, $username, $email, $hash, $userId);
    $stmt->execute();
    $stmt->close();

    foreach (['app_device_keys', 'app_notify_tokens', 'web_passkeys', 'push_subscriptions', 'push_queue',
              'notification_prefs', 'password_resets', 'notifications', 'greeting_log', 'usage_visits'] as $table) {
        if (!apv_table_exists($conn, $table)
            || $conn->query("SHOW COLUMNS FROM `{$table}` LIKE 'user_id'")->num_rows === 0) {
            continue;
        }
        $stmt = $conn->prepare("DELETE FROM `{$table}` WHERE user_id = ?");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }
}
