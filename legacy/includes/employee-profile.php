<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Employee profile shared lists
|--------------------------------------------------------------------------
| Contract types and districts used by My Employee Profile, HR Operations,
| the HR Directory and the employee reports.
|
| Contract types replaced the old Staff / Temp / Casual / Consultant list:
| Staff became "Full time" and Temp became "Temporary". The column was an
| ENUM in some installs, so employee_ensure_contract_types() widens it to
| VARCHAR and renames the old values once (also
| database/migrations/2026_12_11_employee_contract_types.sql).
*/

if (!defined('EMPLOYEE_CONTRACT_TYPES')) {
    define('EMPLOYEE_CONTRACT_TYPES', ['Full time', 'Part time', 'Temporary', 'Contract', 'Consultant', 'Internship', 'Volunteer', 'Casual']);
    /** Old stored value => current value. */
    define('EMPLOYEE_CONTRACT_LEGACY', ['Staff' => 'Full time', 'Temp' => 'Temporary']);
}

if (!function_exists('employee_contract_type')) {
    /** A posted or stored contract type in its current spelling, or '' if unknown. */
    function employee_contract_type(?string $value): string
    {
        $value = trim((string)$value);
        $value = EMPLOYEE_CONTRACT_LEGACY[$value] ?? $value;
        foreach (EMPLOYEE_CONTRACT_TYPES as $type) {
            if (strcasecmp($type, $value) === 0) {
                return $type;
            }
        }
        return '';
    }

    /** Widen employee_directory.contract_type and rename old values. Once per request. */
    function employee_ensure_contract_types(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $col = $conn->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employee_directory' AND COLUMN_NAME = 'contract_type'");
            $type = $col ? strtolower((string)($col->fetch_assoc()['COLUMN_TYPE'] ?? '')) : '';
            if ($type === '') {
                return;
            }
            if (str_starts_with($type, 'enum') || preg_match('/^(var)?char\((\d+)\)/', $type, $m) && (int)$m[2] < 30) {
                $conn->query('ALTER TABLE employee_directory MODIFY contract_type VARCHAR(50) NULL DEFAULT NULL');
            }
            $old = $conn->query("SELECT 1 FROM employee_directory WHERE contract_type IN ('Staff', 'Temp') LIMIT 1");
            if ($old && $old->fetch_row()) {
                foreach (EMPLOYEE_CONTRACT_LEGACY as $from => $to) {
                    $stmt = $conn->prepare('UPDATE employee_directory SET contract_type = ? WHERE contract_type = ?');
                    if ($stmt) {
                        $stmt->bind_param('ss', $to, $from);
                        $stmt->execute();
                        $stmt->close();
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('employee_ensure_contract_types: ' . $e->getMessage());
        }
    }

    /** Uganda districts, A-Z (same list as the application forms). */
    function employee_districts(): array
    {
        require_once __DIR__ . '/application-forms.php';
        return apf_uganda_districts();
    }
}
