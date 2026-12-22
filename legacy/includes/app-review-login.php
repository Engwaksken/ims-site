<?php
declare(strict_types=1);

/*
| Demo account for app store reviewers (Settings > Mobile App, Super Admin only).
| Google's reviewers cannot read the emailed sign-in code, so ONE chosen account may use a fixed
| code instead. Everything else stays: the password is still needed, and every other account
| still gets an emailed code.
|   system_settings: app_review_enabled, app_review_user_id, app_review_code_hash
| Checked again at every step, so switching it off, or giving the account a higher role, works at once.
*/

/** Only these built-in roles; added roles are refused because they can carry extra permissions. */
const ARL_ROLES = ['Applicant', 'Member', 'Staff'];
/** Wrong fixed codes allowed per account, over all sessions. */
const ARL_MAX_WRONG = 10;
const ARL_WINDOW = 3600;

/** ['enabled' => bool, 'user_id' => int, 'hash' => string] */
function arl_settings(mysqli $conn): array
{
    $v = [];
    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings
        WHERE setting_key IN ('app_review_enabled', 'app_review_user_id', 'app_review_code_hash')");
    while ($res && ($row = $res->fetch_assoc())) {
        $v[(string)$row['setting_key']] = (string)$row['setting_value'];
    }
    return [
        'enabled' => ($v['app_review_enabled'] ?? '0') === '1',
        'user_id' => (int)($v['app_review_user_id'] ?? 0),
        'hash' => $v['app_review_code_hash'] ?? '',
    ];
}

/** The code hash when this account may sign in with the fixed code right now, else ''. */
function arl_hash_for(mysqli $conn, int $userId): string
{
    try {
        $s = arl_settings($conn);
        if (!$s['enabled'] || $s['hash'] === '' || $userId <= 0 || $s['user_id'] !== $userId) {
            return '';
        }
        $stmt = $conn->prepare('SELECT role FROM users WHERE user_id = ? AND is_active = 1');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $role = (string)($stmt->get_result()->fetch_assoc()['role'] ?? '');
        $stmt->close();
        return in_array($role, ARL_ROLES, true) ? $s['hash'] : '';
    } catch (Throwable $e) {
        error_log('app review login: ' . $e->getMessage());
        return ''; // any doubt: the normal emailed code
    }
}

/** Too many wrong fixed codes lately, counted over all sessions. */
function arl_locked(int $userId): bool
{
    return ims_rate_limit_too_many('appreview:' . $userId, ARL_MAX_WRONG, ARL_WINDOW);
}

/** True when $code is this account's fixed code. Counts wrong tries. */
function arl_verify(mysqli $conn, int $userId, string $code): bool
{
    if (arl_locked($userId)) {
        return false;
    }
    $hash = arl_hash_for($conn, $userId);
    if ($hash !== '' && password_verify($code, $hash)) {
        return true;
    }
    ims_rate_limit_hit('appreview:' . $userId, ARL_WINDOW);
    return false;
}

/** Null when $code is a usable fixed code, else what is wrong with it. */
function arl_code_error(string $code): ?string
{
    if (!preg_match('/\A[0-9]{6}\z/', $code)) {
        return 'The fixed code must be 6 digits.';
    }
    if (count(array_unique(str_split($code))) < 3 || str_contains('01234567890', $code) || str_contains('09876543210', $code)) {
        return 'Choose a code that is harder to guess, not one like 111111 or 123456.';
    }
    return null;
}
