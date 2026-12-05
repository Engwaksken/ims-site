<?php
declare(strict_types=1);

/*
| The old Employee Directory was replaced by the HR Directory (hr-directory.php),
| which shows the same staff list plus leave, contracts and HR file status and is
| also open to the Executive Director. Profile approval is in HR Operations.
| This address is kept so old links and bookmarks still work.
*/

require_once __DIR__ . '/includes/config.php';
check_login();

$query = array_filter([
    'q' => mb_substr(trim((string)($_GET['search'] ?? '')), 0, 100),
    'department' => max(0, (int)($_GET['department'] ?? 0)) ?: '',
    'contract' => in_array($_GET['contract'] ?? '', ['Staff', 'Consultant', 'Temp', 'Casual'], true) ? (string)$_GET['contract'] : '',
], fn($v) => $v !== '');

header('Location: hr-directory' . ($query ? '?' . http_build_query($query) : ''), true, 301);
exit;
