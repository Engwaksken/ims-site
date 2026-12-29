<?php
declare(strict_types=1);

/*
| Organization figures (organization-figures.php) and the Executive Director
| and Board dashboards. Fundraising, risks and monthly finance figures are kept
| here because nothing else in the IMS holds them; every other figure is read
| from the module that owns it. One person enters a figure and another checks it;
| the dashboards count only what was checked (pm_figure_checks). The Board dashboard shows organization totals
| only: no staff names, no departments, nothing that points to one person.
*/

require_once __DIR__ . '/management-actions.php';
require_once __DIR__ . '/quarter-appraisals.php';
require_once __DIR__ . '/portfolio.php';
require_once __DIR__ . '/budget-lines.php';
require_once __DIR__ . '/charts.php';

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
        $conn->query("CREATE TABLE IF NOT EXISTS pm_figure_checks (
            kind VARCHAR(10) NOT NULL,
            ref_id INT NOT NULL,
            state VARCHAR(10) NOT NULL DEFAULT 'Waiting',
            removing TINYINT(1) NOT NULL DEFAULT 0,
            version INT NOT NULL DEFAULT 1,
            entered_by INT NULL,
            entered_at DATETIME NULL,
            checked_by INT NULL,
            checked_at DATETIME NULL,
            note VARCHAR(500) NULL,
            checked_values TEXT NULL,
            PRIMARY KEY (kind, ref_id),
            KEY idx_pm_check_state (state)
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

/**
 * Who enters and who checks each kind of figure. Nobody checks their own entry.
 * The Administrator role (IT) enters risks only and never money: see ims_apply_figure_owners() in area-roles.php.
 */
const OD_ACCESS = [
    'funding' => ['edit' => ['performance.funding_edit', ['Finance', 'Accountant'], 'Keep the fundraising pipeline'],
        'check' => ['performance.funding_check', ['Executive Director'], 'Check fundraising entries made by someone else']],
    'risks' => ['edit' => ['performance.risks_edit', ['Operations/Admin', 'Safeguarding Officer', 'Administrator'], 'Keep the risk register'],
        'check' => ['performance.risks_check', ['Executive Director'], 'Check risk entries made by someone else']],
    'finance' => ['edit' => ['performance.finance_edit', ['Finance', 'Accountant'], 'Keep the monthly income, spending and reserves figures'],
        'check' => ['performance.finance_check', ['Finance', 'Executive Director'], 'Check monthly finance figures entered by someone else']],
];

function od_can_edit(string $tab): bool
{
    return isset(OD_ACCESS[$tab]) && ims_allowed(...OD_ACCESS[$tab]['edit']);
}

function od_can_check(string $tab): bool
{
    return isset(OD_ACCESS[$tab]) && ims_allowed(...OD_ACCESS[$tab]['check']);
}

function od_can_view(string $tab): bool
{
    return isset(OD_TABS[$tab]) && (od_can_edit($tab) || od_can_check($tab) || od_can_see_executive());
}

/** The people who can enter ('edit') or check ('check') a kind of figure. */
function od_people(mysqli $conn, string $tab, string $what): array
{
    [$permission, $roles, $label] = OD_ACCESS[$tab][$what];
    ims_allowed($permission, $roles, $label); // registered on first use
    return hr_rows($conn, 'SELECT DISTINCT u.user_id, u.full_name FROM users u JOIN ims_role_permissions p ON p.role_name = u.role WHERE u.is_active = 1 AND p.perm_key = ? ORDER BY u.full_name', 's', [ims_action_key($permission)]);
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

const OD_TABLES = ['funding' => ['pm_funding', 'funding_id'], 'risks' => ['pm_risks', 'risk_id'], 'finance' => ['pm_finance', 'finance_id']];

/** ref_id => check, with the names. A line without one was never checked. */
function od_checks(mysqli $conn, string $tab): array
{
    return array_column(hr_rows($conn, 'SELECT c.*, a.full_name AS entered_name, b.full_name AS checked_name FROM pm_figure_checks c LEFT JOIN users a ON a.user_id = c.entered_by LEFT JOIN users b ON b.user_id = c.checked_by WHERE c.kind = ?', 's', [$tab]), null, 'ref_id');
}

/** The lines as they were last checked: the only ones that count on the dashboards. Same order as od_records(). */
function od_checked(mysqli $conn, string $tab): array
{
    $names = array_column(hr_rows($conn, 'SELECT user_id, full_name FROM users'), 'full_name', 'user_id');
    $rows = [];
    foreach (od_checks($conn, $tab) as $id => $c) {
        $r = json_decode((string)$c['checked_values'], true);
        if (is_array($r)) {
            $rows[] = ['id' => (int)$id, 'owner_name' => $names[(int)($r['owner_id'] ?? 0)] ?? null] + $r;
        }
    }
    usort($rows, match ($tab) {
        'funding' => fn($a, $b) => [array_search($a['stage'], ['Negotiating', 'Applied', 'Prospect', 'Won', 'Lost'], true), $a['decision_on'] ?? '9999', $a['id']] <=> [array_search($b['stage'], ['Negotiating', 'Applied', 'Prospect', 'Won', 'Lost'], true), $b['decision_on'] ?? '9999', $b['id']],
        'risks' => fn($a, $b) => [$a['status'] === 'Closed', -$a['likelihood'] * $a['impact'], $a['id']] <=> [$b['status'] === 'Closed', -$b['likelihood'] * $b['impact'], $b['id']],
        default => fn($a, $b) => $b['period'] <=> $a['period'],
    });
    return $rows;
}

/** Lines waiting for a second person. */
function od_waiting(mysqli $conn, string $tab): array
{
    [$table, $key] = OD_TABLES[$tab];
    return hr_rows($conn, "SELECT t.$key AS id, c.entered_by, c.entered_at, u.full_name AS entered_name FROM $table t LEFT JOIN pm_figure_checks c ON c.kind = ? AND c.ref_id = t.$key LEFT JOIN users u ON u.user_id = c.entered_by WHERE t.removed_at IS NULL AND COALESCE(c.state, 'Waiting') = 'Waiting' ORDER BY c.entered_at", 's', [$tab]);
}

/** Tells the people who can check, without the figures. */
function od_ask_for_check(mysqli $conn, string $tab, int $id, int $uid): void
{
    foreach (od_people($conn, $tab, 'check') as $p) {
        if ((int)$p['user_id'] !== $uid) {
            try {
                notify_user((int)$p['user_id'], OD_TABS[$tab][0] . ' entry to check', 'Someone entered or changed a line under Organization Figures. It counts on the dashboards after you check it.', 'info', $id, "figures_$tab");
            } catch (Throwable $e) {
                error_log('od_ask_for_check: ' . $e->getMessage());
            }
        }
    }
}

/**
 * The second person's answer. $version is the one they were looking at, so a
 * line that changed in the meantime is never approved unseen.
 */
function od_decide(mysqli $conn, string $tab, int $id, int $version, bool $approve, string $note, int $uid): array
{
    if (!od_can_check($tab)) {
        return hr_result(false, 'You cannot check these figures.');
    }
    $note = pm_text($note, 500);
    if (!$approve && $note === '') {
        return hr_result(false, 'Write what needs to be corrected.');
    }
    [$table, $key] = OD_TABLES[$tab];
    $conn->begin_transaction();
    try {
        hr_exec($conn, "INSERT IGNORE INTO pm_figure_checks (kind, ref_id, version) SELECT ?, $key, 0 FROM $table WHERE $key = ? AND removed_at IS NULL", 'si', [$tab, $id]);
        $c = hr_row($conn, 'SELECT * FROM pm_figure_checks WHERE kind = ? AND ref_id = ? FOR UPDATE', 'si', [$tab, $id]);
        $row = hr_row($conn, "SELECT * FROM $table WHERE $key = ? AND removed_at IS NULL FOR UPDATE", 'i', [$id]);
        $problem = match (true) {
            !$c || !$row => 'That line no longer exists.',
            $c['state'] !== 'Waiting' => 'That line is not waiting for a check.',
            (int)$c['entered_by'] === $uid => 'Someone else must check what you entered.',
            (int)$c['version'] !== $version => 'That line changed while you were looking at it. Please look at it again.',
            default => '',
        };
        if ($problem !== '') {
            $conn->rollback();
            return hr_result(false, $problem);
        }
        $removing = (int)$c['removing'] === 1;
        if ($approve && $removing) {
            $ok = hr_exec($conn, "UPDATE $table SET removed_at = NOW() WHERE $key = ?", 'i', [$id]) !== false
                && hr_exec($conn, 'DELETE FROM pm_figure_checks WHERE kind = ? AND ref_id = ?', 'si', [$tab, $id]) !== false;
        } elseif ($approve) {
            $ok = hr_exec($conn, "UPDATE pm_figure_checks SET state = 'Checked', checked_by = ?, checked_at = NOW(), note = NULL, checked_values = ? WHERE kind = ? AND ref_id = ?", 'issi',
                [$uid, json_encode(array_diff_key($row, ['removed_at' => 1, 'created_at' => 1]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $tab, $id]) !== false;
        } else {
            // A refused removal leaves the line as it was; other changes in it still need correcting.
            $same = $removing && !od_differences((array)json_decode((string)$c['checked_values'], true), $row);
            $ok = hr_exec($conn, 'UPDATE pm_figure_checks SET state = ?, removing = 0, note = ? WHERE kind = ? AND ref_id = ?', 'sssi', [$same ? 'Checked' : 'Returned', $note, $tab, $id]) !== false;
        }
        if (!$ok) {
            throw new RuntimeException('not saved');
        }
        pm_log($conn, $tab, $id, ($removing ? 'Removal ' : '') . ($approve ? 'checked' : 'sent back'), $note, $uid);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('od_decide: ' . $e->getMessage());
        return hr_result(false, 'It could not be saved.');
    }
    if (!$approve && $c['entered_by']) {
        try {
            notify_user((int)$c['entered_by'], OD_TABS[$tab][0] . ($removing ? ': removal refused' : ' entry sent back'), $note, 'warning', $id, "figures_$tab");
        } catch (Throwable $e) {
            error_log('od_decide notify: ' . $e->getMessage());
        }
    }
    return hr_result(true, $approve ? ($removing ? 'Removed.' : 'Checked. It now counts on the dashboards.') : 'Sent back.');
}

/** What a waiting change does to the checked line: "income was 100". */
function od_differences(array $old, array $new): array
{
    $notes = [];
    foreach ($new as $column => $value) {
        if (array_key_exists($column, $old) && (is_numeric($value) && is_numeric($old[$column]) ? (float)$old[$column] !== (float)$value : (string)$old[$column] !== (string)$value)) {
            $was = (string)($old[$column] ?? '');
            $notes[] = $column === 'owner_id' ? 'the responsible person changed'
                : (['title' => 'the title', 'decision_on' => 'the decision date', 'review_on' => 'the next review', 'mitigation' => 'what we do about it'][$column] ?? $column)
                    . ' was ' . ($was === '' ? 'empty' : (in_array($column, ['amount', 'income', 'spending', 'reserves'], true) ? number_format((float)$was) : $was));
        }
    }
    return $notes;
}

/** Add or change one record; the old values stay in pm_log. */
function od_save(mysqli $conn, string $tab, array $post, int $uid): array
{
    if (!od_can_edit($tab)) {
        return hr_result(false, 'You cannot change these figures.');
    }
    [$table, $key] = OD_TABLES[$tab];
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
    $check = $old ? hr_row($conn, 'SELECT checked_values, state, removing FROM pm_figure_checks WHERE kind = ? AND ref_id = ?', 'si', [$tab, $id]) : null;
    if ($tab === 'finance' && !empty($check['checked_values']) && $v['period'] !== $old['period']) {
        return hr_result(false, 'The month of a checked line cannot change. Remove the line and add the right month.');
    }
    $notes = $old ? od_differences($old, $v) : [];
    if ($old && !$notes && $check && $check['state'] !== 'Returned' && !(int)$check['removing']) {
        return hr_result(true, 'Nothing was changed.');
    }
    $columns = array_keys($v);
    $conn->begin_transaction();
    // The check first, so nobody can approve the old version meanwhile.
    $held = !$old || od_wait_for_check($conn, $tab, $id, $uid);
    $ok = !$held ? false : ($old
        ? hr_exec($conn, "UPDATE $table SET " . implode(' = ?, ', $columns) . " = ? WHERE $key = ?", $types . 'i', [...array_values($v), $id])
        : hr_exec($conn, "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')', $types, array_values($v)));
    if ($ok === false || (!$old && !od_wait_for_check($conn, $tab, (int)$ok, $uid))) {
        $conn->rollback();
        return hr_result(false, 'It could not be saved.');
    }
    pm_log($conn, $tab, $id ?: (int)$ok, $old ? 'Changed' : 'Added', implode("\n", $notes) ?: $name, $uid);
    $conn->commit();
    od_ask_for_check($conn, $tab, $id ?: (int)$ok, $uid);
    return hr_result(true, 'Saved. It counts on the dashboards after someone else checks it.');
}

function od_wait_for_check(mysqli $conn, string $tab, int $id, int $uid, bool $removing = false): bool
{
    return hr_exec($conn, "INSERT INTO pm_figure_checks (kind, ref_id, state, removing, version, entered_by, entered_at) VALUES (?, ?, 'Waiting', ?, 1, ?, NOW())
        ON DUPLICATE KEY UPDATE state = 'Waiting', removing = VALUES(removing), version = version + 1, entered_by = VALUES(entered_by), entered_at = VALUES(entered_at), note = NULL", 'siii', [$tab, $id, $removing ? 1 : 0, $uid]) !== false;
}

function od_remove(mysqli $conn, string $tab, int $id, int $uid): array
{
    if (!od_can_edit($tab)) {
        return hr_result(false, 'You cannot change these figures.');
    }
    [$table, $key] = OD_TABLES[$tab];
    // A line that counts on the dashboards needs a second person to take it away.
    if (hr_row($conn, "SELECT c.ref_id FROM pm_figure_checks c JOIN $table t ON t.$key = c.ref_id WHERE c.kind = ? AND c.ref_id = ? AND t.removed_at IS NULL AND c.checked_values IS NOT NULL", 'si', [$tab, $id])) {
        if (!od_wait_for_check($conn, $tab, $id, $uid, true)) {
            return hr_result(false, 'It could not be saved.');
        }
        pm_log($conn, $tab, $id, 'Removal asked for', '', $uid);
        od_ask_for_check($conn, $tab, $id, $uid);
        return hr_result(true, 'It is removed after someone else agrees.');
    }
    if (hr_exec($conn, "UPDATE $table SET removed_at = NOW() WHERE $key = ? AND removed_at IS NULL", 'i', [$id]) !== 1) {
        return hr_result(false, 'That line no longer exists.');
    }
    hr_exec($conn, 'DELETE FROM pm_figure_checks WHERE kind = ? AND ref_id = ?', 'si', [$tab, $id]);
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
    $out = ['year' => $year, 'goals' => [], 'strategic_pct' => null, 'strategic_plan' => 0, 'work_pct' => null, 'work_plan' => 0, 'work' => ['total' => 0, 'done' => 0, 'overdue' => 0]];

    $plan = array_values(array_filter(pm_plans($conn, 'Strategic', $year), fn($p) => $p['status'] === 'Approved'))[0] ?? null;
    if ($plan) {
        $items = pm_items($conn, (int)$plan['plan_id']);
        $out['strategic_plan'] = (int)$plan['plan_id'];
        $out['strategic_pct'] = pm_plan_pct($items, $figures);
        foreach ($items as $id => $i) {
            if (in_array($i['kind'], ['Goal', 'Objective'], true)) {
                $out['goals'][] = ['id' => (int)$id, 'kind' => $i['kind'], 'label' => pm_item_label($i), 'pct' => $figures[$id]['pct'] ?? null];
            }
        }
    }
    $overdue = [];
    foreach (pm_plans($conn, 'Organizational', $year) as $p) {
        if ($p['status'] !== 'Approved') {
            continue;
        }
        $items = pm_items($conn, (int)$p['plan_id']);
        $out['work_plan'] = (int)$p['plan_id'];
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

    $funding = od_checked($conn, 'funding');
    $out['funding'] = [];
    foreach (OD_STAGES as $stage) {
        $rows = array_filter($funding, fn($f) => $f['stage'] === $stage && (!in_array($stage, ['Won', 'Lost'], true) || str_starts_with((string)$f['decision_on'], (string)$year)));
        $out['funding'][$stage] = ['count' => count($rows), 'amount' => $sum($rows, 'amount')];
    }

    $out['risks'] = array_map(fn($r) => ['title' => $r['title'], 'area' => $r['area'], 'level' => od_risk_level($r), 'mitigation' => (string)$r['mitigation']],
        array_values(array_filter(od_checked($conn, 'risks'), fn($r) => $r['status'] === 'Open')));

    $months = array_values(array_filter(od_checked($conn, 'finance'), fn($m) => str_starts_with($m['period'], (string)$year)));
    $held = array_values(array_filter($months, fn($m) => $m['reserves'] !== null))[0] ?? null;
    $spent = $sum($months, 'spending');
    $reserves = $held ? $sum([$held], 'reserves') : null;
    $out['finance'] = [
        'months' => count($months), 'latest' => $months[0]['period'] ?? null,
        'by_month' => array_reverse(array_map(fn($m) => ['period' => $m['period'], 'income' => $sum([$m], 'income'), 'spending' => $sum([$m], 'spending')], $months)),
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
        $x['weekly'] = ['week' => pm_week_label($last), 'monday' => $last, 'expected' => count($expected), 'sent' => count(array_intersect($expected, $sent))];
        $x['actions'] = array_slice(array_filter(ma_list($conn, (int)$_SESSION['user_id'], 'overdue'), fn($a) => ma_can_manage()), 0, 15);
        $round = qa_ensure_schema($conn) ? (qa_rounds($conn)[0] ?? null) : null;
        $x['appraisals'] = $round ? ['round' => (int)$round['round_id'], 'label' => qa_label($round), 'states' => array_count_values(array_column(qa_progress($conn, $round), 'state'))] : null;
        $x['unchecked'] = array_sum(array_map(fn($tab) => count(od_waiting($conn, $tab)), array_keys(OD_TABS)));
        $out['executive'] = $x;
    }
    return $out;
}

/**
 * The dashboard in a few sentences, written from the same figures as the rest
 * of the page: ['now' => where things stand, 'attention' => what needs action].
 */
function od_summary(array $f): array
{
    $now = $attention = [];
    $n = fn(int $c, string $one, string $many): string => $c . ' ' . ($c === 1 ? $one : $many);
    $year = (int)$f['year'];
    $this_year = (int)date('Y');

    $parts = [];
    foreach (['strategic_pct' => 'strategic plan', 'work_pct' => 'organizational work plan'] as $k => $name) {
        if ($f[$k] !== null) {
            $parts[] = "the $name is at " . pm_num($f[$k]) . '%';
        }
    }
    $gone = $year === $this_year ? (int)floor((int)date('z') / (365 + (int)date('L')) * 100) . "% of $year has passed." : ($year < $this_year ? "$year is over." : "$year has not started yet.");
    $now[] = ($parts ? ucfirst(implode(' and ', $parts)) . '. ' : "There are no plan results for $year yet. ") . $gone;

    $goals = array_values(array_filter($f['goals'], fn($g) => $g['kind'] === 'Goal' && $g['pct'] !== null));
    usort($goals, fn($a, $b) => $b['pct'] <=> $a['pct']);
    if (count($goals) > 1 && $goals[0]['pct'] > end($goals)['pct']) {
        $now[] = 'The goal furthest ahead is ' . $goals[0]['label'] . ' (' . pm_num($goals[0]['pct']) . '%). The one furthest behind is ' . end($goals)['label'] . ' (' . pm_num(end($goals)['pct']) . '%).';
    }
    if ($f['work']['total']) {
        $now[] = 'Deliverables finished in the organizational work plan: ' . $f['work']['done'] . ' of ' . $f['work']['total'] . '.';
    }
    $m = $f['finance'];
    if ($m['income'] !== null && $m['spending'] !== null) {
        $gap = $m['income'] - $m['spending'];
        $now[] = 'Income is ' . od_money($m['income']) . ' and spending is ' . od_money($m['spending']) . ', from ' . $n($m['months'], 'month', 'months') . ' entered.';
        if ($gap < 0) {
            $attention[] = 'Spending is ' . od_money(-$gap) . ' more than income so far.';
        }
    }
    if ($m['cover'] !== null) {
        $now[] = 'At this rate of spending, the reserves would last about ' . pm_num($m['cover']) . ((float)$m['cover'] === 1.0 ? ' month.' : ' months.');
    }
    $open = array_intersect_key($f['funding'], array_flip(['Prospect', 'Applied', 'Negotiating']));
    $count = array_sum(array_column($open, 'count'));
    $won = $f['funding']['Won'];
    if ($count || $won['count']) {
        $amount = in_array(null, array_column($open, 'amount'), true) ? null : (float)array_sum(array_column($open, 'amount'));
        $now[] = 'Funding won in ' . $year . ': ' . ($won['count'] ? $won['count'] . ($won['amount'] !== null ? ', worth ' . od_money($won['amount']) : '') : 'none yet') . '. Still being raised: ' . ($count ? $n($count, 'request', 'requests') . ($amount !== null ? ', worth ' . od_money($amount) : '') : 'nothing') . '.';
    }
    $projects = array_sum($f['projects']);
    if ($projects) {
        $now[] = 'Projects and programs on track: ' . $f['projects']['On track'] . ' of ' . $projects . '.';
    }
    if ($f['actions']['open'] || $f['actions']['done']) {
        $now[] = 'Management actions: ' . $f['actions']['done'] . " done in $year, " . $f['actions']['open'] . ' still open.';
    }

    if ($f['work']['overdue']) {
        $attention[] = $n($f['work']['overdue'], 'deliverable is', 'deliverables are') . ' overdue.';
    }
    if ($f['actions']['overdue']) {
        $attention[] = $n($f['actions']['overdue'], 'management action is', 'management actions are') . ' overdue.';
    }
    if ($f['projects']['At risk']) {
        $attention[] = $n($f['projects']['At risk'], 'project or program is', 'projects or programs are') . ' at risk.';
    }
    $high = array_column(array_filter($f['risks'], fn($r) => $r['level'] === 'High'), 'title');
    if ($high) {
        $attention[] = $n(count($high), 'high risk is', 'high risks are') . ' open: ' . implode('; ', array_slice($high, 0, 3)) . (count($high) > 3 ? '; and ' . (count($high) - 3) . ' more' : '') . '.';
    }
    if (isset($f['executive'])) {
        $x = $f['executive'];
        $late = array_filter($x['departments'], fn($d) => $d['overdue'] > 0);
        if ($late) {
            $attention[] = 'Overdue deliverables in ' . implode(', ', array_map(fn($d) => $d['name'] . ' (' . $d['overdue'] . ')', $late)) . '.';
        }
        if ($x['unchecked']) {
            $attention[] = $n($x['unchecked'], 'line', 'lines') . ' under Organization Figures not checked yet and not counted here.';
        }
        if ($x['kpis']['waiting']) {
            $attention[] = $n($x['kpis']['waiting'], 'KPI is', 'KPIs are') . ' waiting for approval.';
        }
        if ($year === $this_year && $x['weekly']['expected'] > $x['weekly']['sent']) {
            $attention[] = ($x['weekly']['expected'] - $x['weekly']['sent']) . ' of ' . $n($x['weekly']['expected'], 'weekly report', 'weekly reports') . ' for ' . $x['weekly']['week'] . ' not sent.';
        }
    }
    return ['now' => $now, 'attention' => $attention];
}

/**
 * Where each figure leads. What the reader may not open leads to the part of
 * the dashboard that explains it; the Board never leaves the dashboard.
 */
function od_links(array $f): array
{
    $y = (int)$f['year'];
    $out = ['strategic' => '#od-goals', 'work' => '#od-goals', 'work.done' => '#od-projects', 'work.open' => '#od-projects', 'work.overdue' => '#od-projects', 'actions.open' => '#od-projects', 'actions.overdue' => '#od-projects', 'actions.done' => '#od-projects', 'finance' => '#od-finance'];
    foreach ($f['projects'] as $health => $n) {
        $out["project.$health"] = '#od-projects';
    }
    foreach (OD_STAGES as $stage) {
        $out["funding.$stage"] = '#od-funding';
    }
    foreach (['High', 'Medium', 'Low'] as $level) {
        $out["risk.$level"] = '#od-risks';
    }
    foreach ($f['goals'] as $g) {
        $out["goal.{$g['id']}"] = '#od-goals';
    }
    if (!isset($f['executive'])) {
        return $out;
    }
    $x = $f['executive'];
    $out['strategic'] = $f['strategic_plan'] ? "plans?plan={$f['strategic_plan']}&year=$y" : "plans?view=strategic&year=$y";
    foreach ($f['goals'] as $g) {
        $out["goal.{$g['id']}"] = $out['strategic'] . "#item-{$g['id']}";
    }
    $out['work'] = $f['work_plan'] ? "plans?plan={$f['work_plan']}" : "plans?view=organizational&year=$y";
    foreach (['done', 'open', 'overdue'] as $show) {
        $out["work.$show"] = $out['work'] . ($f['work_plan'] ? "&show=$show" : '');
    }
    if (ma_can_manage()) {
        $out = array_merge($out, ['actions.open' => 'action-tracker?show=open', 'actions.overdue' => 'action-tracker?show=overdue', 'actions.done' => "action-tracker?show=done&year=$y"]);
    }
    if (pf_can_view_all()) {
        foreach ($f['projects'] as $health => $n) {
            $out["project.$health"] = 'portfolio?' . http_build_query(['health' => $health] + ($y === (int)date('Y') ? [] : ['year' => $y]));
        }
    }
    foreach (OD_STAGES as $stage) {
        $out["funding.$stage"] = "organization-figures?tab=funding&stage=$stage" . (in_array($stage, ['Won', 'Lost'], true) ? "&year=$y" : '');
    }
    foreach (['High', 'Medium', 'Low'] as $level) {
        $out["risk.$level"] = "organization-figures?tab=risks&level=$level";
    }
    $out['finance'] = "organization-figures?tab=finance&year=$y";
    $staff = pm_can_manage(); // lists of all staff are for HR and administrators
    foreach (['approved', 'waiting', 'unlinked'] as $kpi) {
        $out["kpi.$kpi"] = $staff ? "team-performance?scope=all&year=$y&kpi=$kpi" : '#od-staff';
    }
    $out['weekly'] = $staff ? "weekly-plans?view=team&scope=all&week={$x['weekly']['monday']}#who-reported" : '#od-staff';
    foreach ($x['appraisals']['states'] ?? [] as $state => $n) {
        $out["appraisal.$state"] = $staff ? 'quarterly-appraisals?' . http_build_query(['view' => 'rounds', 'round' => $x['appraisals']['round'], 'state' => $state]) : '';
    }
    return $out;
}

/** The charts of the Summary tab and the PDF, as [title, html]; html is '' when there is nothing to show. */
function od_charts(array $f, bool $pdf = false): array
{
    $to = $pdf ? [] : od_links($f);
    $pct = fn($p) => $p === null ? 'No results' : pm_num($p) . '%';
    $charts = [];
    $goals = array_filter($f['goals'], fn($g) => $g['kind'] === 'Goal');
    $charts[] = ['Progress on strategic goals', ch_bars(array_values(array_map(fn($g) => [$g['label'], $g['pct'], $pct($g['pct']), $to["goal.{$g['id']}"] ?? ''], $goals)), 100)];
    if (isset($f['executive'])) {
        $plans = array_filter($f['executive']['departments'], fn($d) => $d['status'] === 'Approved');
        $charts[] = ['Progress of departmental work plans', ch_bars(array_values(array_map(fn($d) => [$d['name'], $d['pct'], $pct($d['pct']), $pdf ? '' : "plans?plan={$d['plan']}"], $plans)), 100)];
    }
    $w = $f['work'];
    $charts[] = ['Work plan deliverables', ch_pie([['Finished', $w['done'], CH_GOOD, $to['work.done'] ?? ''], ['Not finished, not yet due', $w['total'] - $w['done'] - $w['overdue'], CH_GREY, $to['work.open'] ?? ''], ['Overdue', $w['overdue'], CH_BAD, $to['work.overdue'] ?? '']], 'Work plan deliverables', $pdf)];
    $p = $f['projects'];
    $charts[] = ['Projects and programs', ch_pie([['On track', $p['On track'], CH_GOOD, $to['project.On track'] ?? ''], ['Needs attention', $p['Needs attention'], CH_WARN, $to['project.Needs attention'] ?? ''], ['At risk', $p['At risk'], CH_BAD, $to['project.At risk'] ?? '']], 'Projects and programs', $pdf)];

    $months = array_column($f['finance']['by_month'], null, 'period');
    $groups = [];
    for ($i = 1; $i <= 12; $i++) {
        $r = $months[sprintf('%d-%02d', $f['year'], $i)] ?? null;
        $groups[substr(PM_MONTHS[$i], 0, 3)] = [$r['income'] ?? null, $r['spending'] ?? null];
    }
    $noRate = $months && in_array(null, array_merge(array_column($months, 'income'), array_column($months, 'spending')), true);
    $charts[] = ['Income and spending by month, in UGX', $noRate ? '<p class="ch-none">Some months are in USD and there is no exchange rate in System Settings.</p>' : ch_columns($groups, [['Income', CH_BLUE], ['Spending', CH_ORANGE]], 'Income and spending by month', $pdf, $to['finance'] ?? '')];

    $stages = [];
    foreach ($f['funding'] as $stage => $s) {
        $stages[] = [$stage . (in_array($stage, ['Won', 'Lost'], true) ? ' in ' . $f['year'] : ''), $s['amount'], $s['amount'] === null ? 'No exchange rate' : ch_short($s['amount']), $to["funding.$stage"] ?? ''];
    }
    $charts[] = ['Fundraising by stage, in UGX', array_sum(array_column($f['funding'], 'count')) ? ch_bars($stages) : ''];
    $levels = array_count_values(array_column($f['risks'], 'level'));
    $charts[] = ['Open risks by level', ch_pie([['High', $levels['High'] ?? 0, CH_BAD, $to['risk.High'] ?? ''], ['Medium', $levels['Medium'] ?? 0, CH_WARN, $to['risk.Medium'] ?? ''], ['Low', $levels['Low'] ?? 0, CH_GOOD, $to['risk.Low'] ?? '']], 'Open risks by level', $pdf)];
    return $charts;
}

/** Names what has no chart yet, instead of an empty box for each. */
function od_no_charts(array $charts): string
{
    $none = array_column(array_filter($charts, fn($c) => $c[1] === ''), 0);
    return $none ? '<p class="ch-none">No figures yet for: ' . hr_h(implode('; ', $none)) . '.</p>' : '';
}

/** Summary and charts for the front of the PDF. */
function od_pdf_intro(array $f): string
{
    $s = od_summary($f);
    $list = fn(array $lines) => '<ul>' . implode('', array_map(fn($l) => '<li>' . hr_h($l) . '</li>', $lines)) . '</ul>';
    $html = '<style>.sum td,.charts>tbody>tr>td{border:0;padding:4px 8px 4px 0;width:50%;font-size:10px}.sum ul{margin:0;padding-left:14px}.charts h3,.sum h3{font-size:11px;margin:8px 0 4px}'
        . '.ch-pie td,.ch-legend td,.ch-bars td{border:0;padding:2px 4px;vertical-align:middle}.ch-pie-pic{width:125px}.ch-key{width:12px}.ch-key span{display:block;width:9px;height:9px}.ch-n{text-align:right;white-space:nowrap;width:60px}.ch-name{width:40%}'
        . '.ch-track>div{background:#e5e7eb;height:9px}.ch-track>div>div{background:' . CH_BLUE . ';height:9px}.ch-item{margin-right:12px}.ch-keys{margin:0 0 4px}.ch-none{color:#555}</style>'
        . '<table class="sum"><tr><td><h3>Where we are</h3>' . $list($s['now']) . '</td><td><h3>Needs attention</h3>' . ($s['attention'] ? $list($s['attention']) : '<p>Nothing right now.</p>') . '</td></tr></table><table class="charts"><tbody>';
    $charts = od_charts($f, true);
    foreach (array_chunk(array_filter($charts, fn($c) => $c[1] !== ''), 2) as $pair) {
        $html .= '<tr>' . implode('', array_map(fn($c) => '<td><h3>' . hr_h($c[0]) . '</h3>' . $c[1] . '</td>', $pair)) . (count($pair) < 2 ? '<td></td>' : '') . '</tr>';
    }
    return $html . '</tbody></table>' . od_no_charts($charts) . '<div style="page-break-after:always"></div><h1>All figures</h1>';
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
    foreach ($m['by_month'] as $r) {
        $rows[] = ['Finance', date('F Y', (int)strtotime($r['period'] . '-01')), 'Income ' . od_money($r['income']) . ', spending ' . od_money($r['spending'])];
    }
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
        pmx_pdf($title . ' ' . $f['year'], 'Figures on ' . date('j F Y'), ['Area', 'Measure', 'Figure'], $rows, $file, od_pdf_intro($f));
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
