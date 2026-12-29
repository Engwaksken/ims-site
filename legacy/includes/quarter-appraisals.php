<?php
declare(strict_types=1);

/*
| Quarterly appraisals (quarterly-appraisals.php). HR opens a round for a
| quarter. Each person's appraisal is built from their approved KPIs: the KPI
| categories become the KRAs, with the weights, quarter targets and approved
| results already filled in. It is an ordinary performance_appraisals record
| (round_id set), so the supervisor reviews it on view-appraisal.php.
| The Executive Director's goes to the Board Chair and is not listed for HR.
*/

require_once __DIR__ . '/performance.php';

const QA_DONE = ['reviewed', 'approved', 'completed'];

function qa_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!pm_ensure_schema($conn)) {
        return $ready = false;
    }
    $columns = [
        'performance_appraisals' => ['round_id' => 'INT NULL', 'overall_score' => 'DECIMAL(5,2) NULL', 'total_kra_weight' => 'DECIMAL(6,2) NULL'],
        'appraisal_kpis' => ['source_kpi_id' => 'INT NULL', 'unit' => 'VARCHAR(50) NULL', 'target_value' => 'DECIMAL(18,2) NULL', 'actual_value' => 'DECIMAL(18,2) NULL', 'result_pct' => 'DECIMAL(9,2) NULL'],
    ];
    try {
        $conn->query("CREATE TABLE IF NOT EXISTS pm_rounds (
            round_id INT AUTO_INCREMENT PRIMARY KEY,
            year SMALLINT NOT NULL,
            quarter TINYINT NOT NULL,
            due_date DATE NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'Open',
            opened_by INT NULL,
            opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            closed_by INT NULL,
            closed_at DATETIME NULL,
            UNIQUE KEY uq_pm_round (year, quarter)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        foreach ($columns as $table => $wanted) {
            $have = array_column(hr_rows($conn, 'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', 's', [$table]), 'c');
            if (!$have) {
                error_log("qa_ensure_schema: table $table is missing");
                return $ready = false;
            }
            foreach (array_diff_key($wanted, array_flip($have)) as $column => $definition) {
                $conn->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
            }
            if ($table === 'performance_appraisals' && !in_array('round_id', $have, true)) {
                $conn->query('CREATE UNIQUE INDEX uq_appraisal_round ON performance_appraisals (user_id, round_id)');
            }
        }
    } catch (Throwable $e) {
        error_log('qa_ensure_schema: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = true;
}

function qa_label(array $r): string
{
    return 'Quarter ' . (int)$r['quarter'] . ', ' . (int)$r['year'];
}

/** First and last day of the quarter. */
function qa_period(array $r): array
{
    $first = sprintf('%d-%02d-01', $r['year'], ((int)$r['quarter'] - 1) * 3 + 1);
    return [$first, date('Y-m-t', (int)strtotime($first . ' +2 months'))];
}

function qa_rounds(mysqli $conn): array
{
    return hr_rows($conn, 'SELECT * FROM pm_rounds ORDER BY year DESC, quarter DESC');
}

function qa_round(mysqli $conn, int $id): ?array
{
    return hr_row($conn, 'SELECT * FROM pm_rounds WHERE round_id = ?', 'i', [$id]);
}

function qa_open_round(mysqli $conn, array $post, int $uid): array
{
    if (!pm_can_manage()) {
        return hr_result(false, 'Only HR can open a round.');
    }
    [$year, $quarter, $due] = [(int)($post['year'] ?? 0), (int)($post['quarter'] ?? 0), pm_clean_date($post['due_date'] ?? '')];
    if ($quarter < 1 || $quarter > 4 || $year < 2026 || $year > (int)date('Y') + 1 || !$due || $due < date('Y-m-d')) {
        return hr_result(false, 'Choose the quarter and a deadline that is not in the past.');
    }
    if (qa_period(['year' => $year, 'quarter' => $quarter])[0] > date('Y-m-d')) {
        return hr_result(false, 'That quarter has not started yet.');
    }
    if (hr_row($conn, 'SELECT 1 AS x FROM pm_rounds WHERE year = ? AND quarter = ?', 'ii', [$year, $quarter])) {
        return hr_result(false, 'There is already a round for that quarter.');
    }
    $id = hr_exec($conn, 'INSERT INTO pm_rounds (year, quarter, due_date, opened_by) VALUES (?, ?, ?, ?)', 'iisi', [$year, $quarter, $due, $uid]);
    if (!$id) {
        return hr_result(false, 'The round could not be opened.');
    }
    pm_log($conn, 'round', $id, 'Opened', 'Due ' . pm_date($due), $uid);
    return hr_result(true, 'Round opened. Staff see it on their dashboard now and get a reminder at the next reminder run.', ['id' => $id]);
}

/** Close a round, or open it again with a new deadline. */
function qa_set_round(mysqli $conn, int $id, bool $open, mixed $due, int $uid): array
{
    $r = qa_round($conn, $id);
    if (!$r || !pm_can_manage()) {
        return hr_result(false, 'Only HR can open and close a round.');
    }
    if (!$open) {
        hr_exec($conn, "UPDATE pm_rounds SET status = 'Closed', closed_by = ?, closed_at = NOW() WHERE round_id = ?", 'ii', [$uid, $id]);
        pm_log($conn, 'round', $id, 'Closed', '', $uid);
        return hr_result(true, 'Round closed. Appraisals in it can no longer be changed.');
    }
    $due = pm_clean_date($due);
    if (!$due || $due < date('Y-m-d')) {
        return hr_result(false, 'Give a deadline that is not in the past.');
    }
    hr_exec($conn, "UPDATE pm_rounds SET status = 'Open', due_date = ?, closed_by = NULL, closed_at = NULL WHERE round_id = ?", 'si', [$due, $id]);
    pm_log($conn, 'round', $id, 'Open again', 'Due ' . pm_date($due), $uid);
    return hr_result(true, 'Round is open until ' . pm_date($due) . '.');
}

/** The person's approved KPIs with something to appraise in the quarter. */
function qa_kpis(mysqli $conn, int $userId, array $round): array
{
    $q = (int)$round['quarter'];
    $out = [];
    foreach (hr_rows($conn, "SELECT * FROM kpis WHERE user_id = ? AND fiscal_year = ? AND status IN ('Approved', 'Completed') ORDER BY weight_percentage DESC, kpi_id", 'ii', [$userId, (int)$round['year']]) as $k) {
        $target = (float)($k["q{$q}_target"] ?? 0);
        $actual = $k["q{$q}_actual"];
        if ($target <= 0 && $actual === null) {
            continue;
        }
        $out[(int)$k['kpi_id']] = [
            'title' => (string)$k['kpi_title'], 'category' => (int)$k['category_id'], 'weight' => (float)$k['weight_percentage'], 'unit' => (string)$k['unit_of_measure'],
            'target' => $target > 0 ? $target : null, 'actual' => $actual === null ? null : (float)$actual,
            'pct' => $target > 0 && $actual !== null ? min(9999.0, round((float)$actual / $target * 100, 1)) : null,
        ];
    }
    return $out;
}

function qa_of(mysqli $conn, int $userId, int $roundId): ?array
{
    return hr_row($conn, 'SELECT * FROM performance_appraisals WHERE user_id = ? AND round_id = ?', 'ii', [$userId, $roundId]);
}

/** KRAs of an appraisal, each with its 'kpis'. */
function qa_lines(mysqli $conn, int $appraisalId): array
{
    $kras = [];
    foreach (hr_rows($conn, 'SELECT * FROM appraisal_kras WHERE appraisal_id = ? ORDER BY sort_order, kra_id', 'i', [$appraisalId]) as $k) {
        $kras[(int)$k['kra_id']] = $k + ['kpis' => []];
    }
    foreach (hr_rows($conn, 'SELECT * FROM appraisal_kpis WHERE appraisal_id = ? ORDER BY sort_order, kpi_id', 'i', [$appraisalId]) as $k) {
        if (isset($kras[(int)$k['kra_id']])) {
            $kras[(int)$k['kra_id']]['kpis'][(int)$k['kpi_id']] = $k;
        }
    }
    return $kras;
}

/** Fill a draft from the KPIs as they are now; ratings and comments already given are kept. */
function qa_fill(mysqli $conn, int $appraisalId, int $userId, array $round): void
{
    $ratings = [];
    $comments = [];
    foreach (qa_lines($conn, $appraisalId) as $kra) {
        $comments[$kra['title']] = $kra['emp_comments'];
        foreach ($kra['kpis'] as $k) {
            $ratings[(int)$k['source_kpi_id']] = $k['emp_rating'];
        }
    }
    hr_exec($conn, 'DELETE FROM appraisal_kpis WHERE appraisal_id = ?', 'i', [$appraisalId]);
    hr_exec($conn, 'DELETE FROM appraisal_kras WHERE appraisal_id = ?', 'i', [$appraisalId]);
    $names = array_column(kpi_category_list($conn), 'category_name', 'category_id');
    $groups = [];
    foreach (qa_kpis($conn, $userId, $round) as $id => $k) {
        $groups[mb_substr((string)($names[$k['category']] ?? 'Other KPIs'), 0, 255)][$id] = $k;
    }
    $n = 0;
    $total = 0.0;
    foreach ($groups as $title => $kpis) {
        $title = (string)$title;
        $weight = array_sum(array_column($kpis, 'weight'));
        $total += $weight;
        $kra = hr_exec($conn, 'INSERT INTO appraisal_kras (appraisal_id, sort_order, title, weight, emp_comments, created_at) VALUES (?, ?, ?, ?, ?, NOW())', 'iisds', [$appraisalId, ++$n, $title, $weight, $comments[$title] ?? '']);
        $m = 0;
        foreach ($kpis as $id => $k) {
            $done = $kra && hr_exec($conn, 'INSERT INTO appraisal_kpis (kra_id, appraisal_id, sort_order, title, weight, emp_rating, source_kpi_id, unit, target_value, actual_value, result_pct, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                'iiisdiisddd', [$kra, $appraisalId, ++$m, $k['title'], $k['weight'], $ratings[$id] ?? null, $id, $k['unit'], $k['target'], $k['actual'], $k['pct']]);
            if (!$done) {
                throw new RuntimeException('appraisal line not saved');
            }
        }
    }
    hr_exec($conn, 'UPDATE performance_appraisals SET total_kra_weight = ?, updated_at = NOW() WHERE appraisal_id = ?', 'di', [$total, $appraisalId]);
}

/** Open my appraisal in this round, making or refreshing the draft. */
function qa_start(mysqli $conn, int $uid, array $round): array
{
    $a = qa_of($conn, $uid, (int)$round['round_id']);
    if ($a && $a['status'] !== 'draft') {
        return hr_result(true, '', ['id' => (int)$a['appraisal_id']]);
    }
    if ($round['status'] !== 'Open') {
        return hr_result(false, 'This round is closed.');
    }
    if (!$a && !qa_kpis($conn, $uid, $round)) {
        return hr_result(false, 'You have no approved KPIs with a target or a result in ' . qa_label($round) . '.');
    }
    $reviewer = kpi_is_private($conn, $uid) ? (int)(board_chairs($conn)[0]['user_id'] ?? 0) : mr_supervisor_id($conn, $uid);
    if ($reviewer <= 0 || $reviewer === $uid) {
        return hr_result(false, 'You have no supervisor in the system yet. Ask HR to set one, then start again.');
    }
    $me = hr_row($conn, 'SELECT u.full_name, d.department_name, ed.job_title FROM users u LEFT JOIN employee_directory ed ON ed.user_id = u.user_id LEFT JOIN departments d ON d.department_id = ed.department_id WHERE u.user_id = ? LIMIT 1', 'i', [$uid]);
    $name = (string)(hr_users_by_ids($conn, [$reviewer])[0]['full_name'] ?? '');
    [$from, $to] = qa_period($round);
    $conn->begin_transaction();
    try {
        if ($a) {
            $id = (int)$a['appraisal_id'];
            hr_exec($conn, 'UPDATE performance_appraisals SET supervisor_id = ?, supervisor_name = ? WHERE appraisal_id = ?', 'isi', [$reviewer, $name, $id]);
        } else {
            $id = (int)hr_exec($conn, "INSERT INTO performance_appraisals (user_id, supervisor_id, full_name, department, job_title, supervisor_name, period_from, period_to, discussion_date, status, round_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, NOW(), NOW())",
                'iisssssssi', [$uid, $reviewer, (string)$me['full_name'], (string)$me['department_name'], (string)$me['job_title'], $name, $from, $to, $round['due_date'], (int)$round['round_id']]);
            if (!$id) {
                throw new RuntimeException('appraisal not saved');
            }
        }
        qa_fill($conn, $id, $uid, $round);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('qa_start: ' . $e->getMessage());
        return hr_result(false, 'The appraisal could not be opened. Please try again.');
    }
    return hr_result(true, '', ['id' => $id]);
}

/** Save my ratings and comments; $send passes it to the supervisor. */
function qa_save(mysqli $conn, array $post, int $uid, bool $send): array
{
    $round = qa_round($conn, (int)($post['round_id'] ?? 0));
    $a = $round ? qa_of($conn, $uid, (int)$round['round_id']) : null;
    if (!$a || $a['status'] !== 'draft') {
        return hr_result(false, 'This appraisal was already sent.');
    }
    if ($round['status'] !== 'Open') {
        return hr_result(false, 'This round is closed.');
    }
    $id = (int)$a['appraisal_id'];
    $missing = 0;
    foreach (qa_lines($conn, $id) as $kraId => $kra) {
        // Posted by KPI and by KRA title number, which stay the same when the draft is refreshed.
        hr_exec($conn, 'UPDATE appraisal_kras SET emp_comments = ? WHERE kra_id = ?', 'si', [pm_text($post['comment'][(int)$kra['kpis'][array_key_first($kra['kpis'])]['source_kpi_id']] ?? '', 5000), $kraId]);
        foreach ($kra['kpis'] as $lineId => $k) {
            $r = (int)($post['rating'][(int)$k['source_kpi_id']] ?? 0);
            $r = $r >= 1 && $r <= 5 ? $r : null;
            $missing += $r === null ? 1 : 0;
            hr_exec($conn, 'UPDATE appraisal_kpis SET emp_rating = ? WHERE kpi_id = ?', 'ii', [$r, $lineId]);
        }
    }
    if (!$send) {
        return hr_result(true, 'Saved.');
    }
    if ($missing) {
        return hr_result(false, 'Saved, but not sent: rate every KPI first (' . $missing . ' left).');
    }
    $result = qa_start($conn, $uid, $round); // the latest results and supervisor
    if (!$result['ok']) {
        return $result;
    }
    if (hr_row($conn, 'SELECT 1 AS x FROM appraisal_kpis WHERE appraisal_id = ? AND emp_rating IS NULL', 'i', [$id])) {
        return hr_result(false, 'A KPI was added since you opened this page. Rate it, then send.');
    }
    if (hr_exec($conn, "UPDATE performance_appraisals SET status = 'pending_review', submitted_at = NOW(), updated_at = NOW() WHERE appraisal_id = ? AND status = 'draft'", 'i', [$id]) !== 1) {
        return hr_result(false, 'It could not be sent. Please try again.');
    }
    $a = qa_of($conn, $uid, (int)$round['round_id']);
    pm_log($conn, 'appraisal', $id, 'Sent', '', $uid);
    notify_user((int)$a['supervisor_id'], 'Appraisal to review', $a['full_name'] . ' sent the appraisal for ' . qa_label($round) . '.', 'info', $id, 'performance_appraisal');
    return hr_result(true, 'Appraisal sent to ' . $a['supervisor_name'] . '.', ['sent' => $id]);
}

/** Weighted average of the agreed ratings, or null until every KPI has one. */
function qa_score(mysqli $conn, int $appraisalId): ?float
{
    [$sum, $weights] = [0.0, 0.0];
    foreach (hr_rows($conn, 'SELECT weight, agreed_rating FROM appraisal_kpis WHERE appraisal_id = ?', 'i', [$appraisalId]) as $k) {
        if ($k['agreed_rating'] === null) {
            return null;
        }
        $w = max(0.01, (float)$k['weight']);
        $sum += (int)$k['agreed_rating'] * $w;
        $weights += $w;
    }
    return $weights > 0 ? round($sum / $weights, 2) : null;
}

/** Every member of staff in the round: name, department, supervisor, state. The Executive Director is left out. */
function qa_progress(mysqli $conn, array $round, int $supervisor = 0): array
{
    $done = array_column(hr_rows($conn, 'SELECT * FROM performance_appraisals WHERE round_id = ?', 'i', [(int)$round['round_id']]), null, 'user_id');
    $out = [];
    foreach (pm_staff($conn) as $p) {
        $id = (int)$p['user_id'];
        if (kpi_is_private($conn, $id) || ($supervisor && (int)$p['supervisor_id'] !== $supervisor)) {
            continue;
        }
        $a = $done[$id] ?? null;
        $state = !$a ? (qa_kpis($conn, $id, $round) ? 'Not started' : 'No approved KPIs') : ($a['status'] === 'draft' ? 'Being written' : (in_array($a['status'], QA_DONE, true) ? 'Reviewed' : 'With supervisor'));
        $out[] = ['user_id' => $id, 'name' => $p['name'], 'department' => (string)$p['department_name'], 'supervisor_id' => (int)$p['supervisor_id'], 'state' => $state, 'appraisal_id' => (int)($a['appraisal_id'] ?? 0), 'score' => $state === 'Reviewed' ? $a['overall_score'] : null];
    }
    return $out;
}
