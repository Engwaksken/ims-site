<?php
declare(strict_types=1);

/* The Board dashboard: organization totals only (includes/org-dashboards.php). */

$page_title = 'Board Dashboard';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/org-dashboards.php';
check_role(array_merge(IMS_STAFF_ROLES, [BOARD_CHAIR_ROLE]));
if (!od_can_see_board()) {
    $_SESSION['notification'] = ['message' => 'You do not have access to that page.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}
$executive = false;
$title = 'Board Dashboard';
require __DIR__ . '/includes/org-dashboard-view.php';
