<?php
declare(strict_types=1);

/*
| The organisation's own bank account and mobile money numbers, set on /payment-details and shown
| to members (/make-payment, /my-bookings) and guests (approval email, /my-guest-bookings).
| Nothing is shown until they are set. Table: database/migrations/2026_12_23_payment_details.sql.
*/

/** key => [label, longest value, group, hint] */
const PMD_FIELDS = [
    'bank_name'      => ['Bank Name', 100, 'Bank account', ''],
    'account_name'   => ['Account Name', 150, 'Bank account', 'Exactly as the bank has it'],
    'account_number' => ['Account Number', 40, 'Bank account', ''],
    'branch'         => ['Branch', 100, 'Bank account', ''],
    'swift_code'     => ['SWIFT Code', 11, 'Bank account', 'For payments from abroad'],
    'currency'       => ['Currency', 20, 'Bank account', 'For example UGX'],
    'mtn_number'     => ['MTN Mobile Money', 40, 'Mobile money', 'Phone number or merchant code'],
    'mtn_name'       => ['MTN Registered Name', 150, 'Mobile money', 'The name payers see'],
    'airtel_number'  => ['Airtel Money', 40, 'Mobile money', 'Phone number or merchant code'],
    'airtel_name'    => ['Airtel Registered Name', 150, 'Mobile money', 'The name payers see'],
    'note'           => ['Other Instructions', 500, 'Anything else', ''],
];
const PMD_ROLES = ['Administrator', 'Finance', 'Accountant'];

if (!function_exists('pmd_get')) {

    function pmd_can_edit(): bool
    {
        return ims_allowed('payment_details.edit', PMD_ROLES, 'Set the bank and mobile money details people pay to');
    }

    function pmd_ensure_schema(mysqli $conn): bool
    {
        return (bool)$conn->query('CREATE TABLE IF NOT EXISTS payment_details (
            detail_key VARCHAR(40) NOT NULL PRIMARY KEY,
            detail_value VARCHAR(500) NOT NULL,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    /** Every field, '' when not set. */
    function pmd_get(mysqli $conn): array
    {
        $details = array_fill_keys(array_keys(PMD_FIELDS), '');
        try {
            $result = $conn->query('SELECT detail_key, detail_value FROM payment_details');
            while ($result && $r = $result->fetch_assoc()) {
                if (isset($details[$r['detail_key']])) {
                    $details[$r['detail_key']] = (string)$r['detail_value'];
                }
            }
        } catch (Throwable $e) {
            // The table is made when staff first open /payment-details.
        }
        return $details;
    }

    /** Is there at least one complete way to pay? */
    function pmd_is_set(array $d): bool
    {
        return $d['account_number'] !== '' || $d['mtn_number'] !== '' || $d['airtel_number'] !== '';
    }

    /** Cleans a posted form. Returns [details, null] or [details, message]. */
    function pmd_check(array $in): array
    {
        $d = [];
        foreach (PMD_FIELDS as $key => [$label, $max]) {
            $value = is_string($in[$key] ?? null) ? $in[$key] : '';
            $value = $key === 'note' ? trim(str_replace("\r\n", "\n", $value)) : trim((string)preg_replace('/\s+/u', ' ', $value));
            if (mb_strlen($value) > $max) {
                return [$d + pmd_blank(), "$label is too long."];
            }
            $d[$key] = $value;
        }
        $d['swift_code'] = strtoupper($d['swift_code']);
        $error = null;
        if ($d['account_number'] !== '' || $d['bank_name'] !== '' || $d['account_name'] !== '') {
            if ($d['account_number'] === '' || $d['bank_name'] === '' || $d['account_name'] === '') {
                $error = 'A bank account needs the bank name, account name and account number.';
            } elseif (!preg_match('/^[A-Za-z0-9 \-]{5,40}$/', $d['account_number'])) {
                $error = 'Please check the account number.';
            }
        }
        if (!$error && $d['swift_code'] !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $d['swift_code'])) {
            $error = 'A SWIFT code has 8 or 11 letters and numbers.';
        }
        foreach (['mtn' => 'MTN', 'airtel' => 'Airtel'] as $k => $name) {
            if (!$error && ($d[$k . '_number'] === '') !== ($d[$k . '_name'] === '')) {
                $error = "$name needs both the number and the registered name, so payers can check it.";
            }
            if (!$error && $d[$k . '_number'] !== '' && !preg_match('/^[+*#0-9 \-]{4,40}$/', $d[$k . '_number'])) {
                $error = "Please check the $name number.";
            }
        }
        if (!$error && !pmd_is_set($d)) {
            $error = 'Please add a bank account or a mobile money number.';
        }
        return [$d, $error];
    }

    function pmd_blank(): array
    {
        return array_fill_keys(array_keys(PMD_FIELDS), '');
    }

    /** Saves all fields together. Returns the labels that changed, or null when it failed. */
    function pmd_save(mysqli $conn, array $d, int $userId): ?array
    {
        $old = pmd_get($conn);
        $now = date('Y-m-d H:i:s');
        $changed = [];
        $conn->begin_transaction();
        $stmt = $conn->prepare('INSERT INTO payment_details (detail_key, detail_value, updated_by, updated_at) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE detail_value = VALUES(detail_value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
        foreach (PMD_FIELDS as $key => [$label]) {
            if ($d[$key] === $old[$key]) {
                continue;
            }
            if (!$stmt || !$stmt->bind_param('ssis', $key, $d[$key], $userId, $now) || !$stmt->execute()) {
                error_log('payment-details: ' . $conn->error);
                $conn->rollback();
                return null;
            }
            $changed[$key] = $label;
        }
        $conn->commit();
        return $changed;
    }

    /** Tells the other people who can set the details, so a wrong or unexpected change is noticed. */
    function pmd_notify(mysqli $conn, array $changed, string $byName, int $userId): void
    {
        try {
            require_once __DIR__ . '/mail-function.php';
            $roles = "'" . implode("','", PMD_ROLES) . "'";
            $result = $conn->query("SELECT email FROM users WHERE role IN ($roles) AND is_active = 1 AND email <> ''");
            $to = $result ? array_column($result->fetch_all(MYSQLI_ASSOC), 'email') : [];
            if (!$to) {
                return;
            }
            $what = implode(', ', $changed);
            $when = date('j F Y, g:i A');
            $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
            sendEmail($to, 'Payment details were changed', email_wrapper('<h3>Payment details were changed</h3><p>' . $e($byName) . ' changed the details people pay to on '
                . $when . '.</p><p><strong>Changed:</strong> ' . $e($what) . "</p><p>If you did not expect this, please check them now.</p><a href='" . email_app_url()
                . "payment-details' class='btn'>Check the payment details</a>"),
                "$byName changed the payment details on $when.\nChanged: $what\nIf you did not expect this, please check them now: " . email_app_url() . 'payment-details');
        } catch (Throwable $e) {
            error_log('payment-details email: ' . $e->getMessage());
        }
    }

    /** Plain text for emails and guest pages; '' when nothing is set. */
    function pmd_text(array $d): string
    {
        if (!pmd_is_set($d)) {
            return '';
        }
        $parts = [];
        foreach (['Bank account', 'Mobile money'] as $group) {
            $lines = [];
            foreach (PMD_FIELDS as $key => [$label, , $g]) {
                if ($g === $group && $d[$key] !== '' && ($group !== 'Bank account' || $d['account_number'] !== '')) {
                    $lines[] = "$label: {$d[$key]}";
                }
            }
            if ($lines) {
                $parts[] = implode("\n", $lines);
            }
        }
        if ($d['note'] !== '') {
            $parts[] = $d['note'];
        }
        return implode("\n\n", $parts);
    }

    /**
     * The details as rows with copy buttons, for the member pages. $css is the page's class prefix
     * (mp or pm); the page itself defines copyToClipboard(text, button).
     */
    function pmd_html(array $d, string $css): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (!pmd_is_set($d)) {
            return '<div class="alert alert-warning" role="status"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> '
                . '<span>The payment details are being updated. Please do not pay yet, and contact us for the correct details.</span></div>';
        }
        $label = $css === 'mp' ? 'mp-bank-label' : 'pm-label';
        $value = $css === 'mp' ? 'mp-bank-value' : 'pm-value';
        $html = '';
        foreach (PMD_FIELDS as $key => [$name, , $group]) {
            if ($d[$key] === '' || $key === 'note' || ($group === 'Bank account' && $d['account_number'] === '')) {
                continue;
            }
            $html .= '<div class="' . $css . '-bank-item"><span class="' . $label . '">' . $e($name) . '</span><span class="' . $value . '">' . $e($d[$key])
                . (in_array($key, ['account_name', 'account_number', 'swift_code', 'mtn_number', 'airtel_number'], true)
                    ? ' <button type="button" class="btn btn-secondary btn-sm" aria-label="Copy ' . $e($name) . '" onclick="copyToClipboard(' . $e((string)json_encode($d[$key])) . ', this)"><i class="fas fa-copy" aria-hidden="true"></i></button>' : '')
                . '</span></div>';
        }
        return '<div class="' . ($css === 'mp' ? 'mp-bank' : 'pm-bank-box') . '">' . $html . '</div>'
            . ($d['note'] !== '' ? '<p style="margin-top:14px">' . nl2br($e($d['note'])) . '</p>' : '');
    }
}
