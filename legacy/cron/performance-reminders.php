<?php
declare(strict_types=1);

/*
| Reminders for weekly plans and reports, reviews, plan deadlines, decisions,
| management actions and quarterly appraisals (includes/performance.php). Each reminder is sent once, so it is
| safe to run more often. Cron, working days at 08:00 and 15:00:
|   0 8,15 * * 1-5 php /path/to/legacy/cron/performance-reminders.php
*/

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/performance.php';
require_once __DIR__ . '/../includes/management-actions.php';
require_once __DIR__ . '/../includes/quarter-appraisals.php';
require_once __DIR__ . '/../includes/leave.php';

$conn = db_connect();
if (!$conn instanceof mysqli || !pm_ensure_schema($conn)) {
    fwrite(STDERR, "Planning and performance tables unavailable.\n");
    exit(1);
}

$sent = 0;
$people = array_column(hr_staff_users($conn), null, 'user_id');
/** One reminder per person and key, in the bell and by email. */
$remind = static function (int $user, string $key, string $title, string $text, string $url, int $ref, string $type) use ($conn, &$sent, $people): void {
    if ($user <= 0 || hr_exec($conn, 'INSERT IGNORE INTO pm_reminders (user_id, reminder_key) VALUES (?, ?)', 'is', [$user, $key]) !== 1) {
        return;
    }
    notify_user($user, $title, $text, 'warning', $ref, $type);
    if (!empty($people[$user]['email'])) {
        hr_email((string)$people[$user]['email'], (string)$people[$user]['full_name'], $title, '<p>' . hr_h($text) . '</p><p><a href="' . hr_h(hr_app_url($url)) . '">Open it in the IMS</a></p>');
    }
    $sent++;
};

$now = time();
$today = date('Y-m-d');
$monday = pm_monday();
$last = pm_monday('-1 week');

// Weekly plans and reports, only in the departments HR chose, and not for people on leave.
$away = leave_ensure_schema($conn) ? array_map('intval', array_column(leave_on_leave($conn, $today), 'user_id')) : [];
$weeks = [];
foreach (hr_rows($conn, 'SELECT user_id, week_start, status FROM pm_weeks WHERE week_start IN (?, ?)', 'ss', [$monday, $last]) as $w) {
    $weeks[(int)$w['user_id']][$w['week_start']] = $w['status'];
}
// A late report is only chased once the person has started weekly reporting.
$started = array_column(hr_rows($conn, 'SELECT user_id, MIN(week_start) AS d FROM pm_weeks GROUP BY user_id'), 'd', 'user_id');
foreach (pm_weekly_staff($conn) as $p) {
    $user = (int)$p['user_id'];
    if (in_array($user, $away, true)) {
        continue;
    }
    $this_week = $weeks[$user][$monday] ?? 'Draft';
    if ($this_week === 'Draft' && date('N') <= 4) {
        $late = $now > strtotime($monday . ' ' . PM_PLAN_DUE);
        $remind($user, "plan:$monday:" . ($late ? 'late' : 'due'), $late ? 'Your weekly plan is late' : 'Weekly plan due today', 'Your plan for ' . pm_week_label($monday) . ($late ? ' has not been sent.' : ' is due today at 10:00.'), 'weekly-plans?view=week&week=' . $monday, 0, 'pm_week_home');
    }
    if (in_array($this_week, ['Draft', 'Planned'], true) && (int)date('N') === 5) {
        $remind($user, "report:$monday:due", 'Weekly report due today', 'Your report for ' . pm_week_label($monday) . ' is due today at 17:00.', 'weekly-plans?view=week&week=' . $monday, 0, 'pm_week_home');
    }
    $last_week = $weeks[$user][$last] ?? 'Draft';
    if (isset($started[$user]) && $started[$user] <= $last && in_array($last_week, ['Draft', 'Planned', 'Returned'], true)) {
        $remind($user, "report:$last:late", 'Your weekly report is late', 'Your report for ' . pm_week_label($last) . ($last_week === 'Returned' ? ' was returned and needs your changes.' : ' has not been sent.'), 'weekly-plans?view=week&week=' . $last, 0, 'pm_week_home');
    }
}

// Reports still not reviewed on the Tuesday they are due, then once a week.
$reviews = [];
foreach (hr_rows($conn, "SELECT user_id, week_start FROM pm_weeks WHERE status = 'Submitted'") as $w) {
    if ($today >= date('Y-m-d', (int)strtotime($w['week_start'] . ' ' . PM_REVIEW_DUE))) {
        foreach (pm_reviewers_of($conn, (int)$w['user_id']) as $reviewer) {
            $reviews[$reviewer] = ($reviews[$reviewer] ?? 0) + 1;
        }
    }
}
foreach ($reviews as $reviewer => $n) {
    $remind($reviewer, "review:$monday", 'Weekly reports to review', $n . ($n === 1 ? ' weekly report is' : ' weekly reports are') . ' waiting for your review.', 'weekly-plans?view=team', 0, 'pm_week_team');
}

// KPIs waiting more than two days, once a week for each reviewer.
$kpis = [];
foreach (hr_rows($conn, "SELECT user_id FROM kpis WHERE status IN ('Submitted', 'Under Review') AND submitted_at < DATE_SUB(NOW(), INTERVAL 2 DAY)") as $k) {
    foreach (pm_reviewers_of($conn, (int)$k['user_id']) as $reviewer) {
        $kpis[$reviewer] = ($kpis[$reviewer] ?? 0) + 1;
    }
}
foreach ($kpis as $reviewer => $n) {
    $remind($reviewer, "kpis:$monday", 'KPIs to approve', $n . ($n === 1 ? ' KPI is' : ' KPIs are') . ' waiting for your decision.', 'dashboard', 0, 'pm_dashboard');
}

// Plan deadlines: a week before, then weekly while overdue.
$figures = [];
foreach (hr_rows($conn, "SELECT i.*, p.plan_type, p.start_year FROM pm_items i JOIN pm_plans p ON p.plan_id = i.plan_id
    WHERE p.status = 'Approved' AND i.removed_at IS NULL AND i.responsible_user_id IS NOT NULL AND i.due_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 1 YEAR) AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)") as $i) {
    $year = $i['plan_type'] === 'Strategic' ? (int)date('Y') : (int)$i['start_year'];
    $figures[$year] ??= pm_figures($conn, $year);
    if (($figures[$year][(int)$i['item_id']]['pct'] ?? 0) >= 100) {
        continue;
    }
    $late = $i['due_date'] < $today;
    $remind((int)$i['responsible_user_id'], 'item:' . $i['item_id'] . ':' . ($late ? $monday : $i['due_date']), $late ? 'Deliverable overdue' : 'Deliverable due soon', pm_item_label($i) . ($late ? ' was due on ' : ' is due on ') . pm_date($i['due_date']) . '.', 'plans?plan=' . (int)$i['plan_id'] . '#item-' . (int)$i['item_id'], (int)$i['plan_id'], 'pm_plan');
}

// Management actions: three days before, then weekly while overdue.
foreach (ma_ensure_schema($conn) ? hr_rows($conn, "SELECT * FROM pm_actions WHERE status IN ('Open', 'In progress') AND due_date <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)") : [] as $a) {
    $late = $a['due_date'] < $today;
    $remind((int)$a['owner_id'], 'action:' . $a['action_id'] . ':' . ($late ? $monday : $a['due_date']), $late ? 'Management action overdue' : 'Management action due soon', $a['title'] . ($late ? ' was due on ' : ' is due on ') . pm_date($a['due_date']) . '.', 'action-tracker?id=' . (int)$a['action_id'], (int)$a['action_id'], 'pm_action');
}

// Quarterly appraisals: when a round opens, three days before it is due, then weekly while late.
foreach (qa_ensure_schema($conn) ? hr_rows($conn, "SELECT * FROM pm_rounds WHERE status = 'Open'") : [] as $r) {
    $stage = $r['due_date'] < $today ? 'late:' . $monday : ($r['due_date'] <= date('Y-m-d', strtotime('+3 days')) ? 'soon' : 'open');
    $toReview = [];
    foreach (qa_progress($conn, $r) as $p) {
        if (in_array($p['state'], ['Not started', 'Being written'], true)) {
            $remind($p['user_id'], 'round:' . $r['round_id'] . ':' . $stage, $stage === 'open' ? 'Your quarterly appraisal is open' : ($stage === 'soon' ? 'Your quarterly appraisal is due soon' : 'Your quarterly appraisal is late'), 'Your appraisal for ' . qa_label($r) . ($r['due_date'] < $today ? ' was due on ' : ' is due on ') . pm_date($r['due_date']) . '.', 'quarterly-appraisals', 0, 'pm_round');
        } elseif ($p['state'] === 'With supervisor') {
            $toReview[$p['supervisor_id']] = ($toReview[$p['supervisor_id']] ?? 0) + 1;
        }
    }
    foreach ($toReview as $reviewer => $n) {
        $remind((int)$reviewer, 'rounds:' . $r['round_id'] . ':' . $monday, 'Appraisals to review', $n . ($n === 1 ? ' appraisal is' : ' appraisals are') . ' waiting for your review.', 'quarterly-appraisals?view=team', 0, 'pm_round');
    }
}

echo sprintf("[%s] performance: reminders sent=%d\n", date('Y-m-d H:i:s'), $sent);
