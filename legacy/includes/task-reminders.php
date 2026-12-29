<?php
declare(strict_types=1);

/*
| Task dates: task_date is the END date (one-day tasks have only that);
| start_date is set when a task runs over several days. A repeating rule starts
| on task_date and ends on recurrence_end_date. part_of marks the weekly plan's
| share of a longer or repeating task (performance.php): it holds the week's
| hours and results, and is not listed on My Tasks beside the task itself.
*/

/** Adds the columns above on first use; false when they are not there. */
function task_dates_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        foreach (['start_date' => 'DATE NULL', 'part_of' => 'INT UNSIGNED NULL'] as $column => $definition) {
            $found = $conn->query("SHOW COLUMNS FROM employee_tasks LIKE '$column'");
            if (!$found || ($found->num_rows === 0 && !$conn->query("ALTER TABLE employee_tasks ADD COLUMN $column $definition"))) {
                return $ready = false;
            }
            if ($column === 'part_of' && $found->num_rows === 0) {
                $conn->query('CREATE INDEX idx_employee_tasks_part_of ON employee_tasks (part_of)');
            }
        }
    } catch (Throwable $e) {
        error_log('task_dates_ready: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = true;
}

/** SQL for the first day of task t. */
function task_start_sql(mysqli $conn): string
{
    return task_dates_ready($conn) ? 'COALESCE(t.start_date, t.task_date)' : 't.task_date';
}

/** SQL that leaves out the weekly shares of tasks that are listed themselves. */
function task_listed_sql(mysqli $conn): string
{
    return task_dates_ready($conn) ? ' AND t.part_of IS NULL' : '';
}

/**
 * SQL for "still to be done": work in a weekly report that was sent is reported,
 * so it is not overdue. It can be carried over into the next weekly plan.
 */
function task_unreported_sql(mysqli $conn): string
{
    static $sql = null;
    if ($sql === null) {
        $column = $conn->query("SHOW COLUMNS FROM employee_tasks LIKE 'pm_week_id'");
        $table = $conn->query("SHOW TABLES LIKE 'pm_weeks'");
        $sql = $column && $column->num_rows && $table && $table->num_rows
            ? " AND NOT EXISTS (SELECT 1 FROM pm_weeks rw WHERE rw.week_id = t.pm_week_id AND rw.status IN ('Submitted', 'Approved'))" : '';
    }
    return $sql;
}

/** "Mon 4 Jan" or "Mon 4 Jan to Fri 8 Jan". */
function task_dates_label(array $task): string
{
    $end = date('D j M', (int)strtotime((string)$task['task_date']));
    return !empty($task['start_date']) && $task['start_date'] < $task['task_date'] ? date('D j M', (int)strtotime((string)$task['start_date'])) . ' to ' . $end : $end;
}

if (!function_exists('task_generate_recurring_occurrences')) {
    /** Create today's occurrences for every matching recurring rule, exactly once. */
    function task_generate_recurring_occurrences(mysqli $conn, ?string $date = null): int
    {
        $date ??= date('Y-m-d');
        $weekday = (int)date('N', strtotime($date));
        $stmt = $conn->prepare(
            'SELECT task_id FROM employee_tasks
             WHERE is_recurring=1 AND status="Pending" AND task_date <= ?
               AND (recurrence_end_date IS NULL OR recurrence_end_date >= ?)
               AND FIND_IN_SET(?, recurrence_days) > 0'
        );
        if (!$stmt) return 0;
        $weekdayString = (string)$weekday;
        $stmt->bind_param('sss', $date, $date, $weekdayString);
        $stmt->execute();
        $rules = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $insert = $conn->prepare(
            'INSERT IGNORE INTO employee_tasks
                (title,details,assigned_to,created_by,kpi_source,kpi_id,kra_id,task_frequency,
                 task_date,task_due_at,status,recurrence_parent_id,reminder_at)
             SELECT title,details,assigned_to,created_by,kpi_source,kpi_id,kra_id,task_frequency,
                    ?,IF(task_due_at IS NULL,NULL,CONCAT(?," ",TIME(task_due_at))),"Pending",task_id,
                    IF(reminder_time IS NULL,NULL,CONCAT(?," ",reminder_time))
             FROM employee_tasks WHERE task_id=? AND is_recurring=1'
        );
        if (!$insert) return 0;
        $created = 0;
        foreach ($rules as $rule) {
            $ruleId = (int)$rule['task_id'];
            $insert->bind_param('sssi', $date, $date, $date, $ruleId);
            if ($insert->execute()) $created += max(0, $insert->affected_rows);
        }
        $insert->close();
        return $created;
    }
}

if (!function_exists('task_dispatch_due_reminders')) {
    /** Send each due reminder once. Can be run lazily or from cron. */
    function task_dispatch_due_reminders(mysqli $conn, int $limit = 300): int
    {
        $limit = max(1, min(1000, $limit));
        $result = $conn->query(
            'SELECT task_id,assigned_to,title,task_date,task_due_at FROM employee_tasks
             WHERE reminder_at IS NOT NULL AND reminder_at <= NOW() AND reminder_sent_at IS NULL
               AND status IN ("Pending","In Progress")
             ORDER BY reminder_at ASC LIMIT ' . $limit
        );
        if (!$result) return 0;
        $claim = $conn->prepare(
            'UPDATE employee_tasks SET reminder_sent_at=NOW()
             WHERE task_id=? AND reminder_sent_at IS NULL AND status IN ("Pending","In Progress")'
        );
        if (!$claim) return 0;
        $sent = 0;
        while ($task = $result->fetch_assoc()) {
            $taskId = (int)$task['task_id'];
            $claim->bind_param('i', $taskId);
            $claim->execute();
            if ($claim->affected_rows !== 1) continue;
            if (function_exists('notify_user') && notify_user(
                (int)$task['assigned_to'],
                'Task reminder',
                (string)$task['title'] . ' | Due ' . (string)($task['task_due_at'] ?? $task['task_date']),
                'warning',
                $taskId,
                'employee_task'
            )) $sent++;
        }
        $claim->close();
        $result->free();
        return $sent;
    }
}
