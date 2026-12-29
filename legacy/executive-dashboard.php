<?php
declare(strict_types=1);

/* The Executive Director dashboard (includes/org-dashboards.php). */

$page_title = 'Executive Dashboard';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/org-dashboards.php';
check_role(IMS_STAFF_ROLES);
if (!od_can_see_executive()) {
    $_SESSION['notification'] = ['message' => 'You do not have access to that page.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}
$executive = true;
$title = 'Executive Dashboard';
require __DIR__ . '/includes/org-dashboard-view.php';
