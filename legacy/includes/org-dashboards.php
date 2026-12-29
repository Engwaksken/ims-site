<?php
declare(strict_types=1);

/*
| Organization figures (organization-figures.php) and the Executive Director
| and Board dashboards. Fundraising, risks and monthly finance figures are kept
| here because nothing else in the IMS holds them; every other figure is read
| from the module that owns it. The Board dashboard shows organization totals
| only: no staff names, no departments, nothing that points to one person.
*/

require_once __DIR__ . '/management-actions.php';
require_once __DIR__ . '/quarter-appraisals.php';
require_once __DIR__ . '/portfolio.php';
require_once __DIR__ . '/budget-lines.php';

const OD_STAGES = ['Prospect', 'Applied', 'Negotiating', 'Won', 'Lost'];
const OD_RISK_AREAS = ['Strategic', 'Financial', 'Operational', 'Programme', 'Legal and compliance', 'Reputation', 'Safeguarding', 'Technology'];
const OD_TABS = ['funding' => ['Fundraising', 'fa-hand-holding-dollar'], 'risks' => ['Risks', 'fa-triangle-exclamation'], 'finance' => ['Finance', 'fa-coins']];

function od_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!ma_ensure_schema($conn)) {
        return $ready = false;
    }
    $end = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    try {
        $conn->query("CREATE TABLE IF NOT EXISTS pm_funding (
            funding_id INT AUTO_INCREMENT PRIMARY KEY,
            funder VARCHAR(200) NOT NULL,
            title VARCHAR(300) NOT NULL,
            amount DECIMAL(18,2) NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'UGX',
            stage VARCHAR(20) NOT NULL DEFAULT 'Prospect',
            decision_on DATE NULL,
            owner_id INT NULL,
            note TEXT NULL,
            removed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_pm_funding_stage (stage, decision_on)
        )$end");
        $conn->query("CREATE TABLE IF NOT EXISTS pm_risks (
            risk_id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(300) NOT NULL,
            area VARCHAR(40) NOT NULL,
            likelihood TINYINT NOT NULL,
            impact TINYINT NOT NULL,
            mitigation TEXT NULL,
            owner_id INT NULL,
            review_on DATE NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'Open',
            removed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_pm_risk_status (status)
        )$end");
        $conn->query("CREATE TABLE IF NOT EXISTS pm_finance (
            finance_id INT AUTO_INCREMENT PRIMARY KEY,
            period CHAR(7) NOT NULL,
            income DECIMAL(18,2) NOT NULL,
            spending DECIMAL(18,2) NOT NULL,
            reserves DECIMAL(18,2) NULL,
            currency CHAR(3) NOT NULL DEFAULT 'UGX',
            note TEXT NULL,
            removed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pm_finance_period (period)
        )$end");
    } catch (Throwable $e) {
        error_log('od_ensure_schema: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = true;
}

function od_can_see_executive(): bool
{
    return ims_allowed('performance.executive_dashboard', ['Administrator', 'Executive Director'], 'Open the Executive Director dashboard');
}

function od_can_see_board(): bool
{
    return kpi_is_board_chair() || ims_allowed('performance.board_dashboard', ['Administrator', 'Executive Director', BOARD_CHAIR_ROLE], 'Open the Board dashboard');
}

function od_can_edit(string $tab): bool
{
    return match ($tab) {
        'funding' => ims_allowed('performance.funding_edit', ['Administrator', 'Executive Director', 'Program Director'], 'Keep the fundraising pipeline'),
        'risks' => ims_allowed('performance.risks_edit', ['Administrator', 'Executive Director', 'Operations/Admin'], 'Keep the risk register'),
        'finance' => ims_allowed('performance.finance_edit', ['Administrator', 'Finance', 'Accountant'], 'Keep the monthly income, spending and reserves figures'),
        default => false,
    };
}

function od_can_view(string $tab): bool
{
    return isset(OD_TABS[$tab]) && (od_can_edit($tab) || od_can_see_executive());
}

function od_risk_level(array $r): string
{
    $score = (int)$r['likelihood'] * (int)$r['impact'];
    return $score >= 15 ? 'High' : ($score >= 8 ? 'Medium' : 'Low');
}

function od_records(mysqli $conn, string $tab): array
{
    return match ($tab) {
        'funding' => hr_rows($conn, "SELECT f.*, f.funding_id AS id, u.full_name AS owner_name FROM pm_funding f LEFT JOIN users u ON u.user_id = f.owner_id WHERE f.removed_at IS NULL ORDER BY FIELD(f.stage, 'Negotiating', 'Applied', 'Prospect', 'Won', 'Lost'), f.decision_on IS NULL, f.decision_on"),
        'risks' => hr_rows($conn, "SELECT r.*, r.risk_id AS id, u.full_name AS owner_name FROM pm_risks r LEFT JOIN users u ON u.user_id = r.owner_id WHERE r.removed_at IS NULL ORDER BY r.status = 'Closed', r.likelihood * r.impact DESC, r.risk_id"),
        'finance' => hr_rows($conn, 'SELECT *, finance_id AS id FROM pm_finance WHERE removed_at IS NULL ORDER BY period DESC'),
        default => [],
    };
}

/** Add or change one record; the old values stay in pm_log. */
function od_save(mysqli $conn, string $tab, array $post, int $uid): array
{
    if (!od_can_edit($tab)) {
        return hr_result(false, 'You cannot change these figures.');
    }
    [$table, $key] = ['funding' => ['pm_funding', 'funding_id'], 'risks' => ['pm_risks', 'risk_id'], 'finance' => ['pm_finance', 'finance_id']][$tab];
    $id = (int)($post['id'] ?? 0);
    $old = $id ? hr_row($conn, "SELECT * FROM $table WHERE $key = ? AND removed_at IS NULL", 'i', [$id]) : null;
    if ($id && !$old) {
        return hr_result(false, 'That line no longer exists.');
    }
    $currency = in_array($post['currency'] ?? '', ['UGX', 'USD'], true) ? (string)$post['currency'] : 'UGX';
    $owner = (int)($post['owner_id'] ?? 0);
    if ($owner && !in_array($owner, array_map('intval', array_column(hr_staff_users($conn), 'user_id')), true)) {
        return hr_result(false, 'Choose a member of staff.');
    }
    if ($tab === 'funding') {
        $amount = pm_number($post['amount'] ?? '');
        $on = pm_clean_date($post['decision_on'] ?? '');
        $v = ['funder' => pm_text($post['funder'] ?? '', 200), 'title' => pm_text($post['title'] ?? '', 300), 'amount' => $amount, 'currency' => $currency, 'stage' => (string)($post['stage'] ?? ''), 'decision_on' => $on, 'owner_id' => $owner ?: null, 'note' => pm_text($post['note'] ?? '', 2000)];
        if ($v['funder'] === '' || $v['title'] === '' || $amount === null || $amount === false || $amount < 0 || $on === false || !in_array($v['stage'], OD_STAGES, true)) {
            return hr_result(false, 'Give the funder, what it is for, an amount and a stage.');
        }
        if ($v['stage'] === 'Won' && !$on) {
            return hr_result(false, 'Give the date it was won, so it counts in the right year.');
        }
        $types = 'ssdsssis';
        $name = $v['funder'] . ': ' . $v['title'];
    } elseif ($tab === 'risks') {
        $on = pm_clean_date($post['review_on'] ?? '');
        $v = ['title' => pm_text($post['title'] ?? '', 300), 'area' => (string)($post['area'] ?? ''), 'likelihood' => (int)($post['likelihood'] ?? 0), 'impact' => (int)($post['impact'] ?? 0), 'mitigation' => pm_text($post['mitigation'] ?? '', 5000), 'owner_id' => $owner ?: null, 'review_on' => $on, 'status' => ($post['status'] ?? '') === 'Closed' ? 'Closed' : 'Open'];
        if ($v['title'] === '' || !in_array($v['area'], OD_RISK_AREAS, true) || min($v['likelihood'], $v['impact']) < 1 || max($v['likelihood'], $v['impact']) > 5 || $on === false) {
            return hr_result(false, 'Give the risk, its area, and how likely and how serious it is.');
        }
        $types = 'ssiisiss';
        $name = $v['title'];
    } else {
        $v = ['period' => (string)($post['period'] ?? ''), 'income' => pm_number($post['income'] ?? ''), 'spending' => pm_number($post['spending'] ?? ''), 'reserves' => pm_number($post['reserves'] ?? ''), 'currency' => $currency, 'note' => pm_text($post['note'] ?? '', 2000)];
        if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $v['period']) || $v['period'] > date('Y-m')) {
            return hr_result(false, 'Choose a month that is not in the future.');
        }
        if (!is_float($v['income']) || !is_float($v['spending']) || $v['reserves'] === false || $v['income'] < 0 || $v['spending'] < 0) {
            return hr_result(false, 'Give the income and the spending as numbers.');
        }
        $same = hr_row($conn, 'SELECT finance_id, removed_at FROM pm_finance WHERE period = ? AND finance_id <> ?', 'si', [$v['period'], $id]);
        if ($same && !$same['removed_at']) {
            return hr_result(false, 'That month is already there. Open it to correct it.');
        }
        if ($same) {
            hr_exec($conn, 'DELETE FROM pm_finance WHERE finance_id = ?', 'i', [(int)$same['finance_id']]);
        }
        $types = 'sdddss';
        $name = $v['period'];
    }
    $columns = array_keys($v);
    $ok = $old
        ? hr_exec($conn, "UPDATE $table SET " . implode(' = ?, ', $columns) . " = ? WHERE $key = ?", $types . 'i', [...array_values($v), $id])
        : hr_exec($conn, "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')', $types, array_values($v));
    if ($ok === false) {
        return hr_result(false, 'It could not be saved.');
    }
    $notes = [];
    foreach ($old ? $v : [] as $column => $new) {
        if ((is_float($new) ? (float)$old[$column] !== $new : (string)$old[$column] !== (string)$new)) {
            $notes[] = str_replace('_', ' ', $column) . ' was ' . ($old[$column] ?? 'empty');
        }
    }
    pm_log($conn, $tab, $id ?: (int)$ok, $old ? 'Changed' : 'Added', implode("\n", $notes) ?: $name, $uid);
    return hr_result(true, 'Saved.');
}

function od_remove(mysqli $conn, string $tab, int $id, int $uid): array
{
    if (!od_can_edit($tab)) {
        return hr_result(false, 'You cannot change these figures.');
    }
    [$table, $key] = ['funding' => ['pm_funding', 'funding_id'], 'risks' => ['pm_risks', 'risk_id'], 'finance' => ['pm_finance', 'finance_id']][$tab];
    if (hr_exec($conn, "UPDATE $table SET removed_at = NOW() WHERE $key = ? AND removed_at IS NULL", 'i', [$id]) !== 1) {
        return hr_result(false, 'That line no longer exists.');
    }
    pm_log($conn, $tab, $id, 'Removed', '', $uid);
    return hr_result(true, 'Removed.');
}

/* ======================================================================
 | Dashboard figures
 * ==================================================================== */

/** "UGX 1,250,000"; '-' when there is no figure. */
function od_money(?float $v, string $currency = 'UGX'): string
{
    return $v === null ? '-' : $currency . ' ' . number_format($v);
}

/**
 * Everything both dashboards show, for one year. Money is in UGX at the rate in
 * System Settings; an amount that cannot be converted makes its total null
 * rather than too low. What names people or departments is under 'executive',
 * which is only built when $executive is true.
 */
function od_figures(mysqli $conn, int $year, bool $executive): array
{
    $rate = ims_usd_ugx_rate($conn);
    $sum = static function (array $rows, string $column) use ($rate): ?float {
        $total = 0.0;
        foreach ($rows as $r) {
            $ugx = ims_convert_amount((float)$r[$column], (string)$r['currency'], 'UGX', $rate);
            if ($ugx === null) {
                return null;
            }
            $total += $ugx;
        }
        return $total;
    };
    $figures = pm_figures($conn, $year);
    $out = ['year' => $year, 'goals' => [], 'strategic_pct' => null, 'work_pct' => null, 'work' => ['total' => 0, 'done' => 0, 'overdue' => 0]];

    $plan = array_values(array_filter(pm_plans($conn, 'Strategic', $year), fn($p) => $p['status'] === 'Approved'))[0] ?? null;
    if ($plan) {
        $items = pm_items($conn, (int)$plan['plan_id']);
        $out['strategic_pct'] = pm_plan_pct($items, $figures);
        foreach ($items as $id => $i) {
            if (in_array($i['kind'], ['Goal', 'Objective'], true)) {
                $out['goals'][] = ['kind' => $i['kind'], 'label' => pm_item_label($i), 'pct' => $figures[$id]['pct'] ?? null];
            }
        }
    }
    $overdue = [];
    foreach (pm_plans($conn, 'Organizational', $year) as $p) {
        if ($p['status'] !== 'Approved') {
            continue;
        }
        $items = pm_items($conn, (int)$p['plan_id']);
        $out['work_pct'] = pm_plan_pct($items, $figures);
        foreach ($items as $id => $i) {
            $pct = $figures[$id]['pct'] ?? null;
            $out['work']['total']++;
            $out['work']['done'] += $pct >= 100 ? 1 : 0;
            if (pm_is_overdue($i, $pct)) {
                $out['work']['overdue']++;
                $overdue[] = ['plan' => (int)$p['plan_id'], 'id' => $id, 'label' => pm_item_label($i), 'due' => $i['due_date'], 'pct' => $pct];
            }
        }
    }

    $out['actions'] = ma_counts($conn, $year);

    $funding = od_records($conn, 'funding');
    $out['funding'] = [];
    foreach (OD_STAGES as $stage) {
        $rows = array_filter($funding, fn($f) => $f['stage'] === $stage && (!in_array($stage, ['Won', 'Lost'], true) || str_starts_with((string)$f['decision_on'], (string)$year)));
        $out['funding'][$stage] = ['count' => count($rows), 'amount' => $sum($rows, 'amount')];
    }

    $out['risks'] = array_map(fn($r) => ['title' => $r['title'], 'area' => $r['area'], 'level' => od_risk_level($r), 'mitigation' => (string)$r['mitigation']],
        array_values(array_filter(od_records($conn, 'risks'), fn($r) => $r['status'] === 'Open')));

    $months = array_values(array_filter(od_records($conn, 'finance'), fn($m) => str_starts_with($m['period'], (string)$year)));
    $held = array_values(array_filter($months, fn($m) => $m['reserves'] !== null))[0] ?? null;
    $spent = $sum($months, 'spending');
    $reserves = $held ? $sum([$held], 'reserves') : null;
    $out['finance'] = [
        'months' => count($months), 'latest' => $months[0]['period'] ?? null,
        'income' => $months ? $sum($months, 'income') : null, 'spending' => $months ? $spent : null,
        'reserves' => $reserves, 'reserves_at' => $held['period'] ?? null,
        // How long the reserves would last at this year's average monthly spending.
        'cover' => $reserves !== null && $spent > 0 ? round($reserves / ($spent / count($months)), 1) : null,
    ];

    $lines = bva_compute($conn, min(date('Y-m-d'), "$year-12-31"))['lines'];
    $out['budget'] = [];
    foreach (array_unique(array_column($lines, 'currency')) as $currency) {
        $t = bva_total(array_filter($lines, fn($l) => $l['currency'] === $currency));
        $out['budget'][$currency] = ['budget' => $t['current'], 'spent' => $t['ytd'], 'remaining' => $t['remaining']];
    }

    $health = ['On track' => 0, 'Needs attention' => 0, 'At risk' => 0];
    foreach (pf_ensure_schema($conn) ? pf_portfolio($conn, $year) : [] as $p) {
        if (isset($health[$p['health']])) {
            $health[$p['health']]++;
        }
    }
    $out['projects'] = $health;

    if ($executive) {
        $x = ['overdue' => array_slice($overdue, 0, 15), 'departments' => [], 'kpis' => ['approved' => 0, 'waiting' => 0, 'unlinked' => 0]];
        foreach (pm_plans($conn, 'Departmental', $year) as $p) {
            $items = pm_items($conn, (int)$p['plan_id']);
            $x['departments'][] = ['plan' => (int)$p['plan_id'], 'name' => (string)$p['title'], 'status' => (string)$p['status'], 'lines' => count($items),
                'pct' => $p['status'] === 'Approved' ? pm_plan_pct($items, $figures) : null,
                'overdue' => $p['status'] === 'Approved' ? count(array_filter($items, fn($i) => pm_is_overdue($i, $figures[(int)$i['item_id']]['pct'] ?? null))) : 0];
        }
        $roles = kpi_ed_roles($conn);
        foreach (hr_rows($conn, 'SELECT k.status, k.plan_item_id FROM kpis k JOIN users u ON u.user_id = k.user_id WHERE k.fiscal_year = ? AND u.role NOT IN (' . implode(',', array_fill(0, count($roles), '?')) . ')', 'i' . str_repeat('s', count($roles)), [$year, ...$roles]) as $k) {
            $approved = in_array($k['status'], ['Approved', 'Completed'], true);
            $x['kpis']['approved'] += $approved ? 1 : 0;
            $x['kpis']['unlinked'] += $approved && !$k['plan_item_id'] ? 1 : 0;
            $x['kpis']['waiting'] += in_array($k['status'], ['Submitted', 'Under Review'], true) ? 1 : 0;
        }
        $last = pm_monday('-1 week');
        $expected = array_map('intval', array_column(pm_weekly_staff($conn), 'user_id'));
        $sent = array_map('intval', array_column(hr_rows($conn, "SELECT user_id FROM pm_weeks WHERE week_start = ? AND status IN ('Submitted', 'Approved')", 's', [$last]), 'user_id'));
        $x['weekly'] = ['week' => pm_week_label($last), 'expected' => count($expected), 'sent' => count(array_intersect($expected, $sent))];
        $x['actions'] = array_slice(array_filter(ma_list($conn, (int)$_SESSION['user_id'], 'overdue'), fn($a) => ma_can_manage()), 0, 15);
        $round = qa_ensure_schema($conn) ? (qa_rounds($conn)[0] ?? null) : null;
        $x['appraisals'] = $round ? ['label' => qa_label($round), 'states' => array_count_values(array_column(qa_progress($conn, $round), 'state'))] : null;
        $out['executive'] = $x;
    }
    return $out;
}

/** The dashboard as plain lines [area, measure, figure] for the PDF and CSV. */
function od_lines(array $f): array
{
    $pct = fn($p) => $p === null ? 'No results yet' : pm_num($p) . '%';
    $rows = [['Strategic plan', 'Progress', $pct($f['strategic_pct'])]];
    foreach ($f['goals'] as $g) {
        $rows[] = ['Strategic plan', $g['kind'] . ' ' . $g['label'], $pct($g['pct'])];
    }
    array_push($rows, ['Organizational work plan', 'Progress', $pct($f['work_pct'])], ['Organizational work plan', 'Deliverables completed', $f['work']['done'] . ' of ' . $f['work']['total']], ['Organizational work plan', 'Deliverables overdue', (string)$f['work']['overdue']]);
    if (isset($f['executive'])) {
        $x = $f['executive'];
        foreach ($x['departments'] as $d) {
            $rows[] = ['Departments', $d['name'], $d['status'] === 'Approved' ? $pct($d['pct']) . ($d['overdue'] ? ', ' . $d['overdue'] . ' overdue' : '') : $d['status']];
        }
        array_push($rows, ['KPIs', 'Approved', (string)$x['kpis']['approved']], ['KPIs', 'Waiting for approval', (string)$x['kpis']['waiting']], ['KPIs', 'Not linked to a plan', (string)$x['kpis']['unlinked']],
            ['Weekly reports', $x['weekly']['week'], $x['weekly']['sent'] . ' of ' . $x['weekly']['expected'] . ' sent']);
        foreach ($x['appraisals']['states'] ?? [] as $state => $n) {
            $rows[] = ['Appraisals, ' . $x['appraisals']['label'], $state, (string)$n];
        }
    }
    array_push($rows, ['Management actions', 'Open', (string)$f['actions']['open']], ['Management actions', 'Overdue', (string)$f['actions']['overdue']], ['Management actions', 'Done in ' . $f['year'], (string)$f['actions']['done']]);
    foreach ($f['projects'] as $health => $n) {
        $rows[] = ['Projects and programs', $health, (string)$n];
    }
    foreach ($f['funding'] as $stage => $s) {
        $rows[] = ['Fundraising', $stage . (in_array($stage, ['Won', 'Lost'], true) ? ' in ' . $f['year'] : ''), $s['count'] . ', ' . od_money($s['amount'])];
    }
    $m = $f['finance'];
    array_push($rows, ['Finance', 'Income in ' . $f['year'], od_money($m['income'])], ['Finance', 'Spending in ' . $f['year'], od_money($m['spending'])], ['Finance', 'Reserves' . ($m['reserves_at'] ? ' at the end of ' . date('F Y', (int)strtotime($m['reserves_at'] . '-01')) : ''), od_money($m['reserves'])], ['Finance', 'Months the reserves would cover', $m['cover'] === null ? '-' : pm_num($m['cover'])]);
    foreach ($f['budget'] as $currency => $b) {
        array_push($rows, ["Budget lines in $currency", 'Budget', od_money($b['budget'], $currency)], ["Budget lines in $currency", 'Spent', od_money($b['spent'], $currency)], ["Budget lines in $currency", 'Remaining after commitments', od_money($b['remaining'], $currency)]);
    }
    foreach ($f['risks'] as $r) {
        $rows[] = ['Risks', $r['title'] . ($r['mitigation'] !== '' ? "\nAnswer: " . $r['mitigation'] : ''), $r['level']];
    }
    return $rows;
}

function od_export(array $f, string $title, string $format): never
{
    $rows = od_lines($f);
    $file = strtolower(str_replace(' ', '-', $title)) . '-' . $f['year'];
    if ($format === 'pdf') {
        require_once __DIR__ . '/performance-export.php';
        pmx_pdf($title . ' ' . $f['year'], 'Figures on ' . date('j F Y'), ['Area', 'Measure', 'Figure'], $rows, $file);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Area', 'Measure', 'Figure']);
    foreach ($rows as $r) {
        fputcsv($out, array_map(fn($c) => preg_match('/^[=+\-@\t\r]/', $c) && $c !== '-' ? "'" . $c : $c, $r));
    }
    exit;
}
