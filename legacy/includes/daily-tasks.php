<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| My tasks for today (dashboard)
|--------------------------------------------------------------------------
| The signed-in person's My Tasks for today plus unfinished ones from earlier
| days: assigned to them, or that they were invited to. Same rules as the
| Today and Overdue views of my-tasks.php.
*/

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/task-reminders.php';
require_once __DIR__ . '/task-collaborators.php';

const DTK_LIMIT = 100;

/** May this person open My Tasks? Same permission as the page itself. */
function dtk_allowed(): bool
{
    return ims_perm_check(IMS_STAFF_ROLES, dirname(__DIR__) . '/my-tasks.php') ?? auth_has_role(IMS_STAFF_ROLES);
}

/**
 * @return array{open:list<array>,overdue:list<array>,done:list<array>,overdue_total:int}|null null when tasks are unavailable
 */
function dtk_today(mysqli $conn, int $uid): ?array
{
    if ($uid <= 0 || !dtk_allowed()) {
        return null;
    }

    try {
        $exists = $conn->query("SHOW TABLES LIKE 'employee_tasks'");
        if (!$exists || $exists->num_rows === 0) {
            return null;
        }

        $today = date('Y-m-d');
        // Repeating tasks become real tasks on the day itself; do it here too,
        // so they show before My Tasks is opened.
        task_generate_recurring_occurrences($conn, $today);

        $mine = 't.is_recurring = 0' . task_listed_sql($conn) . ' AND (t.assigned_to = ?';
        $start = task_start_sql($conn);
        $dates = task_dates_ready($conn) ? 't.start_date' : 'NULL AS start_date';
        $types = 'i';
        $params = [$uid];
        if (task_collab_ready($conn)) {
            $mine .= ' OR ' . task_collab_visible_sql();
            $types .= 'i';
            $params[] = $uid;
        }
        $mine .= ')';

        $fetch = static function (string $sql, string $date) use ($conn, $types, $params): array {
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                throw new RuntimeException(ims_db_error($conn->error));
            }
            $values = array_merge($params, [$date]);
            $stmt->bind_param($types . 's', ...$values);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return $rows;
        };

        $select = 'SELECT t.task_id, t.title, t.details, t.status, ' . $dates . ', t.task_date, t.task_due_at, t.task_frequency,
                          t.assigned_to, t.created_by, creator.full_name AS creator_name, assignee.full_name AS assignee_name
                     FROM employee_tasks t
                     LEFT JOIN users creator ON creator.user_id = t.created_by
                     LEFT JOIN users assignee ON assignee.user_id = t.assigned_to';

        $rows = $fetch("$select WHERE $mine AND t.status <> 'Cancelled' AND ? BETWEEN $start AND t.task_date
            ORDER BY FIELD(t.status, 'In Progress', 'Pending', 'Completed'), t.task_due_at IS NULL, t.task_due_at, t.created_at LIMIT " . DTK_LIMIT, $today);
        $overdueWhere = "$mine AND t.status IN ('Pending', 'In Progress') AND t.task_date < ?" . task_unreported_sql($conn);
        $overdue = $fetch("$select WHERE $overdueWhere ORDER BY t.task_date DESC, t.task_due_at LIMIT 10", $today);
        $total = count($overdue) < 10 ? count($overdue)
            : (int)$fetch("SELECT COUNT(*) AS n FROM employee_tasks t WHERE $overdueWhere", $today)[0]['n'];

        return [
            'open' => array_values(array_filter($rows, static fn(array $t): bool => $t['status'] !== 'Completed')),
            'overdue' => $overdue,
            'done' => array_values(array_filter($rows, static fn(array $t): bool => $t['status'] === 'Completed')),
            'overdue_total' => $total,
        ];
    } catch (Throwable $e) {
        error_log('[daily-tasks] ' . $e->getMessage());
        return null;
    }
}
