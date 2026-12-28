<?php

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/usage-log.php';

check_role(['Administrator', 'Programs Lead', 'MEAL Lead']);

// Handle Clear Old Logs
if (isset($_POST['clear_old_logs']) && ims_allowed('activity_log.clear', ['Administrator'], 'Clear old activity logs')) {
    $days_to_keep = intval($_POST['days_to_keep']);
    
    // Validate days
    $valid_days = [30, 60, 90, 180, 365];
    if (!in_array($days_to_keep, $valid_days)) {
        send_notification($_SESSION['user_id'], 'Invalid days selected', 'danger');
        header("Location: activity_log");
        exit();
    }
    
    // Calculate cutoff date
    $cutoff_date = date('Y-m-d H:i:s', strtotime("-$days_to_keep days"));
    
    // Count logs to be deleted
    $count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM activity_log WHERE action_time < ?");
    $count_stmt->bind_param('s', $cutoff_date);
    $count_stmt->execute();
    $count = (int)$count_stmt->get_result()->fetch_assoc()['total'];
    $count_stmt->close();
    
    // Delete old logs
    $delete_stmt = $conn->prepare("DELETE FROM activity_log WHERE action_time < ?");
    $delete_stmt->bind_param('s', $cutoff_date);
    if ($delete_stmt->execute()) {
        $count += ul_clear_before($conn, $cutoff_date); // web and mobile app visits
        log_action($_SESSION['user_id'], 'Clear Activity Logs', 'activity_log', null, "Deleted $count log entries older than $days_to_keep days");
        send_notification($_SESSION['user_id'], "Successfully deleted $count old log entries", 'success');
    } else {
        send_notification($_SESSION['user_id'], 'Error clearing logs: ' . ims_db_error($conn->error), 'danger');
    }
    
    header("Location: activity_log");
    exit();
}

// Export web users, mobile app visits or sign-ins
if (isset($_GET['usage_export']) && ims_allowed('activity_log.usage', ['Administrator'], 'See web users, mobile app use and sign-ins')) {
    $what = in_array($_GET['usage_export'], ['web', 'app', 'signins'], true) ? $_GET['usage_export'] : 'web';
    $days = ul_period($_GET['days'] ?? 30);
    $person = max(0, (int)($_GET['person'] ?? 0));
    $names = ['web' => 'web_users', 'app' => 'mobile_app', 'signins' => 'sign_ins'];

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $names[$what] . '_' . date('Y-m-d_His') . '.csv"');
    $output = fopen('php://output', 'w');
    if ($what === 'signins') {
        fputcsv($output, ['Time', 'Person', 'Username', 'Role', 'Action', 'Details', 'IP Address']);
        foreach (ul_signins($conn, ul_since($days), $person, 10000) as $r) {
            fputcsv($output, array_map('ims_csv_safe', [$r['created_at'], $r['full_name'] ?? 'Unknown', $r['username'] ?? '', $r['role'] ?? '',
                $r['action'], $r['details'] ?? '', $r['ip_address'] ?? '']));
        }
    } else {
        fputcsv($output, ['Started', 'Last active', 'Person', 'Username', 'Role', 'Device type', 'Device model', 'System', 'Browser', 'App version', 'Pages opened', 'IP Address']);
        foreach (ul_visits($conn, $what, ul_since($days), $person, 10000) as $r) {
            fputcsv($output, array_map('ims_csv_safe', [$r['started_at'], $r['last_seen_at'], $r['full_name'] ?? 'Unknown', $r['username'] ?? '', $r['role'] ?? '',
                $r['device_type'], $r['device_model'], $r['os'], $r['browser'], $what === 'app' ? ul_version_label((string)($r['app_version'] ?? '')) : '', $r['page_views'], $r['ip_address']]));
        }
    }
    fclose($output);
    log_action($_SESSION['user_id'], 'Export Usage Logs', 'usage_visits', null, 'Exported ' . str_replace('_', ' ', $names[$what]) . ' to CSV');
    exit();
}

// Handle Export Logs
if (isset($_GET['export'])) {
    require_once __DIR__ . '/includes/super-delete.php'; // sd_key()
    require_once __DIR__ . '/includes/activity-log-source.php';
    $see_usage = ims_allowed('activity_log.usage', ['Administrator'], 'See web users, mobile app use and sign-ins');
    $result = als_rows($conn, $see_usage, als_filters($_GET), 10000); // Limit to prevent timeout
    if ($result === false) {
        send_notification($_SESSION['user_id'], 'Could not export logs.', 'danger');
        header("Location: activity_log");
        exit();
    }
    
    // Generate CSV
    $filename = 'activity_log_' . date('Y-m-d_His') . '.csv';
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    
    // CSV headers
    fputcsv($output, ['Date', 'Time', 'User', 'Username', 'Role', 'Action', 'Module', 'Description', 'Record ID', 'IP Address']);
    
    // CSV data
    foreach ($result as $row) {
        // ims_csv_safe(): neutralise spreadsheet formulas (= + - @ TAB CR).
        fputcsv($output, array_map('ims_csv_safe', [
            date('Y-m-d', strtotime($row['action_time'])),
            date('H:i:s', strtotime($row['action_time'])),
            $row['full_name'] ?? 'Unknown',
            $row['username'] ?? '',
            $row['role'] ?? '',
            $row['action'] ?? '',
            $row['module'] ?? '',
            $row['description'] ?? '',
            $row['record_id'] ?? '',
            $row['ip_address'] ?? ''
        ]));
    }
    
    fclose($output);
    
    // Log export action
    log_action($_SESSION['user_id'], 'Export Activity Logs', 'activity_log', null, "Exported activity logs to CSV");
    
    exit();
}

// If no valid action, redirect
header("Location: activity_log");
exit();
?>