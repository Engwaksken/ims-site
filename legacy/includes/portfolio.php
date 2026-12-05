<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Projects & Programs dashboard (portfolio.php)
|--------------------------------------------------------------------------
| One view of every project and program: who leads it, status, timeline,
| workplan progress (workplans -> workplan_milestones -> workplan_deliverables),
| indicator achievement, budget, and what needs follow-up.
|
| Follow-up = automatic flags (no lead, no workplan, overdue activities,
| behind schedule, ending soon, end date passed, indicators behind) plus
| follow-up items people add and assign (portfolio_followups).
|
| Leads live in portfolio_leads (entity_type Project|Program, entity_id) so
| the projects and programs tables are not altered. programs.id and
| projects.project_id are the keys, as in workplans.entity_id.
|
| Visibility: portfolio.view_all sees everything; anyone else sees the
| projects/programs they lead and follow-ups assigned to them.
*/

require_once __DIR__ . '/hr.php'; // hr_rows/hr_row/hr_exec/hr_email/hr_h/hr_app_url/hr_result
require_once __DIR__ . '/workplan-stats.php'; // wp_column_exists

const PF_HEALTH = [
    'At risk'         => 'badge-danger',
    'Needs attention' => 'badge-warning',
    'On track'        => 'badge-success',
    'Closed'          => 'badge-secondary',
];
const PF_ENDING_SOON_DAYS = 60;
const PF_BEHIND_POINTS = 15;   // progress this many points behind time elapsed = flag
const PF_AT_RISK_POINTS = 25;  // ... this many = at risk
const PF_AT_RISK_OVERDUE = 3;  // this many overdue activities = at risk

function pf_can_view_all(): bool
{
    return ims_allowed('portfolio.view_all', ['Administrator', 'Executive Director', 'Program Director', 'Programs Lead', 'Program Manager', 'MEAL Lead'], 'See every project and program on the Projects & Programs dashboard');
}

function pf_can_manage(): bool
{
    return ims_allowed('portfolio.manage', ['Administrator', 'Executive Director', 'Program Director', 'Programs Lead'], 'Assign project and program leads');
}

function pf_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $tables = [
        "CREATE TABLE IF NOT EXISTS portfolio_leads (
            entity_type VARCHAR(10) NOT NULL,
            entity_id INT NOT NULL,
            lead_user_id INT NULL,
            updated_by INT NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY (entity_type, entity_id),
            KEY idx_pf_lead_user (lead_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS portfolio_followups (
            followup_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            entity_type VARCHAR(10) NOT NULL,
            entity_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            owner_user_id INT NULL,
            due_date DATE NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'Open',
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            done_by INT NULL,
            done_at DATETIME NULL,
            done_note VARCHAR(500) NULL,
            PRIMARY KEY (followup_id),
            KEY idx_pf_fu_entity (entity_type, entity_id, status),
            KEY idx_pf_fu_owner (owner_user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    try {
        foreach ($tables as $sql) {
            if (!$conn->query($sql)) {
                error_log('pf_ensure_schema: ' . $conn->error);
                return $ready = false;
            }
        }
    } catch (Throwable $e) {
        error_log('pf_ensure_schema: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = true;
}

function pf_table_exists(mysqli $conn, string $table): bool
{
    static $cache = [];
    if (!array_key_exists($table, $cache)) {
        $r = hr_row($conn, 'SELECT 1 AS x FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', 's', [$table]);
        $cache[$table] = $r !== null;
    }
    return $cache[$table];
}

function pf_key(string $type, int $id): string
{
    return $type . ':' . $id;
}

/* ======================================================================
 | Building the portfolio
 * ==================================================================== */

/**
 * Every project and program with lead, progress, indicators, flags and health.
 * Keyed "Project:12" / "Program:3".
 */
function pf_portfolio(mysqli $conn, ?int $year = null): array
{
    $year ??= (int)date('Y');
    $today = date('Y-m-d');
    $items = [];

    foreach (hr_rows($conn, 'SELECT p.project_id AS id, p.project_code AS code, p.project_name AS name, p.status, p.start_date, p.end_date, p.budget, p.currency, d.donor_name
                               FROM projects p LEFT JOIN donors d ON d.donor_id = p.donor_id') as $r) {
        $items[pf_key('Project', (int)$r['id'])] = $r + ['type' => 'Project'];
    }
    if (pf_table_exists($conn, 'programs')) {
        foreach (hr_rows($conn, 'SELECT p.id, p.program_code AS code, p.program_name AS name, p.status, p.start_date, p.end_date, p.budget, p.currency, d.donor_name
                                   FROM programs p LEFT JOIN donors d ON d.donor_id = p.donor_id') as $r) {
            $items[pf_key('Program', (int)$r['id'])] = $r + ['type' => 'Program'];
        }
    }
    if (!$items) {
        return [];
    }

    // Leads.
    $leads = [];
    foreach (hr_rows($conn, 'SELECT l.entity_type, l.entity_id, l.lead_user_id, u.full_name, u.email FROM portfolio_leads l LEFT JOIN users u ON u.user_id = l.lead_user_id WHERE l.lead_user_id IS NOT NULL') as $l) {
        $leads[pf_key((string)$l['entity_type'], (int)$l['entity_id'])] = $l;
    }

    // Workplan for the year (or the latest one) per entity, with deliverable stats.
    $wp = [];
    if (pf_table_exists($conn, 'workplans') && pf_table_exists($conn, 'workplan_milestones') && pf_table_exists($conn, 'workplan_deliverables')) {
        $msStatus = wp_column_exists($conn, 'workplan_milestones', 'status');
        foreach (hr_rows(
            $conn,
            "SELECT w.id, w.entity_type, w.entity_id, w.workplan_year,
                    COUNT(DISTINCT wm.id) AS milestones,
                    " . ($msStatus ? "COUNT(DISTINCT CASE WHEN wm.due_date < ? AND COALESCE(wm.status, '') <> 'Completed' THEN wm.id END)" : "COUNT(DISTINCT CASE WHEN wm.due_date < ? THEN NULL END)") . " AS milestones_overdue,
                    COUNT(wd.id) AS activities,
                    SUM(wd.status = 'Completed') AS activities_done,
                    SUM(wd.status <> 'Cancelled' AND wd.status <> 'Completed' AND (wd.status = 'Delayed' OR wd.end_date < ?)) AS activities_overdue,
                    SUM(wd.status <> 'Cancelled' AND wd.status <> 'Completed' AND wd.end_date BETWEEN ? AND DATE_ADD(?, INTERVAL 30 DAY)) AS activities_due_30,
                    ROUND(AVG(CASE WHEN wd.status = 'Cancelled' THEN NULL ELSE COALESCE(wd.progress_percentage, 0) END), 1) AS progress
               FROM workplans w
               LEFT JOIN workplan_milestones wm ON wm.workplan_id = w.id
               LEFT JOIN workplan_deliverables wd ON wd.milestone_id = wm.id
              WHERE w.workplan_year <= ?
              GROUP BY w.id, w.entity_type, w.entity_id, w.workplan_year
              ORDER BY w.workplan_year DESC, w.id DESC",
            'ssssi',
            [$today, $today, $today, $today, $year]
        ) as $w) {
            $k = pf_key((string)$w['entity_type'], (int)$w['entity_id']);
            if (!isset($wp[$k])) { // newest year first: keep the first
                $wp[$k] = $w;
            }
        }
    }

    // Indicator achievement (current vs target, from baseline).
    $ind = [];
    if (pf_table_exists($conn, 'indicators')) {
        $hasProgramCol = wp_column_exists($conn, 'indicators', 'program_id');
        $rows = hr_rows($conn, 'SELECT project_id' . ($hasProgramCol ? ', program_id' : ', NULL AS program_id') . ', baseline_value, target_value, current_value FROM indicators');
        foreach ($rows as $i) {
            $k = (int)($i['program_id'] ?? 0) > 0 ? pf_key('Program', (int)$i['program_id']) : ((int)$i['project_id'] > 0 ? pf_key('Project', (int)$i['project_id']) : null);
            if ($k === null) {
                continue;
            }
            $base = (float)($i['baseline_value'] ?? 0);
            $span = (float)$i['target_value'] - $base;
            $pct = $span != 0.0 ? max(0.0, min(100.0, ((float)$i['current_value'] - $base) / $span * 100)) : ((float)$i['current_value'] >= (float)$i['target_value'] ? 100.0 : 0.0);
            $ind[$k][] = $pct;
        }
    }

    // Open follow-ups.
    $fu = [];
    foreach (hr_rows($conn, "SELECT entity_type, entity_id, COUNT(*) AS n, SUM(due_date IS NOT NULL AND due_date < ?) AS overdue FROM portfolio_followups WHERE status = 'Open' GROUP BY entity_type, entity_id", 's', [$today]) as $f) {
        $fu[pf_key((string)$f['entity_type'], (int)$f['entity_id'])] = $f;
    }

    foreach ($items as $k => &$it) {
        $it['key'] = $k;
        $it['lead_user_id'] = (int)($leads[$k]['lead_user_id'] ?? 0);
        $it['lead_name'] = (string)($leads[$k]['full_name'] ?? '');
        $it['workplan'] = $wp[$k] ?? null;
        $it['indicator_count'] = count($ind[$k] ?? []);
        $it['indicator_pct'] = !empty($ind[$k]) ? round(array_sum($ind[$k]) / count($ind[$k]), 1) : null;
        $it['followups_open'] = (int)($fu[$k]['n'] ?? 0);
        $it['followups_overdue'] = (int)($fu[$k]['overdue'] ?? 0);
        $it['elapsed_pct'] = pf_elapsed_pct((string)($it['start_date'] ?? ''), (string)($it['end_date'] ?? ''), $today);
        $it['days_to_end'] = !empty($it['end_date']) ? hr_days_until((string)$it['end_date']) : null;
        [$it['flags'], $it['health']] = pf_assess($it, $year);
    }
    unset($it);

    uasort($items, function ($a, $b) {
        $rank = ['At risk' => 0, 'Needs attention' => 1, 'On track' => 2, 'Closed' => 3];
        return [$rank[$a['health']], $a['type'], (string)$a['name']] <=> [$rank[$b['health']], $b['type'], (string)$b['name']];
    });
    return $items;
}

function pf_elapsed_pct(string $start, string $end, string $today): ?float
{
    if ($start === '' || $end === '' || $end <= $start) {
        return null;
    }
    $total = (strtotime($end) - strtotime($start));
    $done = (strtotime($today) - strtotime($start));
    return round(max(0, min(100, $done / $total * 100)), 1);
}

function pf_is_closed(array $it): bool
{
    return in_array((string)$it['status'], ['Completed', 'Cancelled', 'Suspended'], true);
}

/** [flags[] (each [severity 'high'|'medium', text]), health]. */
function pf_assess(array $it, int $year): array
{
    if (pf_is_closed($it)) {
        return [[], 'Closed'];
    }
    $flags = [];
    $risk = false;
    $notStarted = in_array((string)$it['status'], ['Pending', 'Planned'], true);

    if (!$it['lead_user_id']) {
        $flags[] = ['medium', 'No lead assigned'];
    }
    $w = $it['workplan'];
    if (!$w && !$notStarted) {
        $flags[] = ['medium', 'No workplan in the IMS'];
    } elseif ($w && (int)$w['workplan_year'] < $year && !$notStarted) {
        $flags[] = ['medium', 'No ' . $year . ' workplan (latest is ' . (int)$w['workplan_year'] . ')'];
    }
    if ($w) {
        $over = (int)$w['activities_overdue'];
        if ($over > 0) {
            $flags[] = [$over >= PF_AT_RISK_OVERDUE ? 'high' : 'medium', $over . ' activit' . ($over === 1 ? 'y' : 'ies') . ' overdue'];
            $risk = $risk || $over >= PF_AT_RISK_OVERDUE;
        }
        $msOver = (int)$w['milestones_overdue'];
        if ($msOver > 0) {
            $flags[] = ['medium', $msOver . ' milestone' . ($msOver === 1 ? '' : 's') . ' past due date'];
        }
        if ((int)$w['activities'] === 0 && !$notStarted) {
            $flags[] = ['medium', 'Workplan has no activities'];
        }
        // Progress against time only for the current year's workplan.
        if ((int)$w['workplan_year'] === (int)date('Y') && (int)$w['activities'] > 0) {
            $yearElapsed = round((int)date('z') / (365 + (int)date('L')) * 100, 1);
            $gap = $yearElapsed - (float)$w['progress'];
            if ($gap >= PF_BEHIND_POINTS) {
                $flags[] = [$gap >= PF_AT_RISK_POINTS ? 'high' : 'medium', 'Workplan ' . (float)$w['progress'] . '% done with ' . $yearElapsed . '% of the year gone'];
                $risk = $risk || $gap >= PF_AT_RISK_POINTS;
            }
        }
    }
    if ($it['days_to_end'] !== null) {
        if ($it['days_to_end'] < 0) {
            $flags[] = ['high', 'End date passed ' . abs($it['days_to_end']) . ' days ago but status is ' . $it['status']];
            $risk = true;
        } elseif ($it['days_to_end'] <= PF_ENDING_SOON_DAYS) {
            $flags[] = ['medium', 'Ends in ' . $it['days_to_end'] . ' days: plan close-out or extension'];
        }
    }
    if ($it['indicator_pct'] !== null && $it['elapsed_pct'] !== null && $it['elapsed_pct'] - $it['indicator_pct'] >= PF_AT_RISK_POINTS) {
        $flags[] = ['medium', 'Indicators ' . $it['indicator_pct'] . '% achieved with ' . $it['elapsed_pct'] . '% of the time used'];
    }
    if ($it['followups_overdue'] > 0) {
        $flags[] = ['high', $it['followups_overdue'] . ' follow-up' . ($it['followups_overdue'] === 1 ? '' : 's') . ' past due'];
        $risk = true;
    }
    return [$flags, $risk ? 'At risk' : ($flags ? 'Needs attention' : 'On track')];
}

/* ======================================================================
 | Detail for one entity (expanded row)
 * ==================================================================== */

/** Overdue and upcoming activities of the entity's workplan. */
function pf_activities(mysqli $conn, int $workplanId): array
{
    $today = date('Y-m-d');
    return hr_rows(
        $conn,
        "SELECT wd.title, wd.status, wd.end_date, wd.progress_percentage, wm.milestone_name, wm.responsible_person,
                (wd.status = 'Delayed' OR wd.end_date < ?) AS is_overdue
           FROM workplan_deliverables wd
           JOIN workplan_milestones wm ON wm.id = wd.milestone_id
          WHERE wm.workplan_id = ? AND wd.status NOT IN ('Completed', 'Cancelled')
            AND (wd.status = 'Delayed' OR wd.end_date <= DATE_ADD(?, INTERVAL 30 DAY))
          ORDER BY is_overdue DESC, wd.end_date
          LIMIT 15",
        'sis',
        [$today, $workplanId, $today]
    );
}

function pf_followups(mysqli $conn, ?string $type = null, ?int $id = null, bool $openOnly = true, int $ownerId = 0): array
{
    $where = [];
    $types = '';
    $params = [];
    if ($type !== null) {
        $where[] = 'f.entity_type = ? AND f.entity_id = ?';
        $types .= 'si';
        array_push($params, $type, (int)$id);
    }
    if ($openOnly) {
        $where[] = "f.status = 'Open'";
    }
    if ($ownerId > 0) {
        $where[] = 'f.owner_user_id = ?';
        $types .= 'i';
        $params[] = $ownerId;
    }
    return hr_rows(
        $conn,
        'SELECT f.*, o.full_name AS owner_name, c.full_name AS created_by_name, d.full_name AS done_by_name
           FROM portfolio_followups f
           LEFT JOIN users o ON o.user_id = f.owner_user_id
           LEFT JOIN users c ON c.user_id = f.created_by
           LEFT JOIN users d ON d.user_id = f.done_by'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . " ORDER BY f.status = 'Open' DESC, f.due_date IS NULL, f.due_date, f.created_at DESC LIMIT 200",
        $types,
        $params
    );
}

/* ======================================================================
 | Actions
 * ==================================================================== */

function pf_entity(mysqli $conn, string $type, int $id): ?array
{
    if ($type === 'Project') {
        return hr_row($conn, 'SELECT project_id AS id, project_code AS code, project_name AS name FROM projects WHERE project_id = ?', 'i', [$id]);
    }
    if ($type === 'Program' && pf_table_exists($conn, 'programs')) {
        return hr_row($conn, 'SELECT id, program_code AS code, program_name AS name FROM programs WHERE id = ?', 'i', [$id]);
    }
    return null;
}

function pf_lead_of(mysqli $conn, string $type, int $id): int
{
    return (int)(hr_row($conn, 'SELECT lead_user_id FROM portfolio_leads WHERE entity_type = ? AND entity_id = ?', 'si', [$type, $id])['lead_user_id'] ?? 0);
}

/** May $uid see this entity (view-all, or its lead)? */
function pf_can_see(mysqli $conn, string $type, int $id, int $uid, bool $viewAll): bool
{
    return $viewAll || pf_lead_of($conn, $type, $id) === $uid;
}

function pf_set_lead(mysqli $conn, string $type, int $id, int $leadId, int $uid): array
{
    $ent = pf_entity($conn, $type, $id);
    if (!$ent) {
        return hr_result(false, 'Project or program not found.');
    }
    $old = pf_lead_of($conn, $type, $id);
    hr_exec(
        $conn,
        'INSERT INTO portfolio_leads (entity_type, entity_id, lead_user_id, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE lead_user_id = VALUES(lead_user_id), updated_by = VALUES(updated_by), updated_at = NOW()',
        'siii',
        [$type, $id, $leadId ?: null, $uid]
    );
    $label = trim(($ent['code'] ? $ent['code'] . ' · ' : '') . $ent['name']);
    if ($leadId && $leadId !== $old) {
        $u = hr_users_by_ids($conn, [$leadId])[0] ?? null;
        if ($u) {
            notify_user($leadId, 'You lead ' . $label, 'You are now the lead for this ' . strtolower($type) . ' on the Projects & Programs dashboard.', 'info', $id, 'portfolio');
            hr_email((string)$u['email'], (string)$u['full_name'], 'You are the lead for ' . $label,
                '<p>You have been made the lead for the ' . strtolower($type) . ' <strong>' . hr_h($label) . '</strong>.</p>'
                . '<p>Keep its workplan activities up to date in the IMS so the dashboard shows real progress. '
                . '<a href="' . hr_h(hr_app_url('portfolio')) . '">Open the Projects &amp; Programs dashboard</a>.</p>');
        }
    }
    if (function_exists('log_action')) {
        log_action($uid, 'Portfolio lead', $type === 'Project' ? 'projects' : 'programs', $id, 'Lead set for ' . $label);
    }
    return hr_result(true, $leadId ? 'Lead saved for ' . $label . '.' : 'Lead removed from ' . $label . '.');
}

function pf_add_followup(mysqli $conn, array $post, int $uid, bool $viewAll): array
{
    $type = in_array($post['entity_type'] ?? '', ['Project', 'Program'], true) ? (string)$post['entity_type'] : '';
    $id = (int)($post['entity_id'] ?? 0);
    $title = mb_substr(trim((string)($post['title'] ?? '')), 0, 255);
    $owner = (int)($post['owner_user_id'] ?? 0) ?: null;
    $due = pf_date((string)($post['due_date'] ?? ''));
    $ent = $type !== '' ? pf_entity($conn, $type, $id) : null;
    if (!$ent || !pf_can_see($conn, $type, $id, $uid, $viewAll)) {
        return hr_result(false, 'Project or program not found.');
    }
    if ($title === '') {
        return hr_result(false, 'Describe what needs to be followed up.');
    }
    $fid = hr_exec($conn, 'INSERT INTO portfolio_followups (entity_type, entity_id, title, owner_user_id, due_date, created_by) VALUES (?, ?, ?, ?, ?, ?)', 'sisisi', [$type, $id, $title, $owner, $due, $uid]);
    if (!$fid) {
        return hr_result(false, 'The follow-up could not be saved.');
    }
    $label = trim(($ent['code'] ? $ent['code'] . ' · ' : '') . $ent['name']);
    if ($owner && $owner !== $uid) {
        $u = hr_users_by_ids($conn, [$owner])[0] ?? null;
        if ($u) {
            $dueTxt = $due ? ' by ' . date('j M Y', strtotime($due)) : '';
            notify_user($owner, 'Follow-up for ' . $label, $title . $dueTxt, 'warning', (int)$fid, 'portfolio');
            hr_email((string)$u['email'], (string)$u['full_name'], 'Follow-up for ' . $label,
                '<p>You have been asked to follow up on <strong>' . hr_h($label) . '</strong>' . hr_h($dueTxt) . ':</p>'
                . '<p style="padding:10px 14px;background:#f5f5f5;border-radius:6px">' . hr_h($title) . '</p>'
                . '<p><a href="' . hr_h(hr_app_url('portfolio')) . '">Open the Projects &amp; Programs dashboard</a> and mark it done when it is resolved.</p>');
        }
    }
    return hr_result(true, 'Follow-up added.');
}

function pf_close_followup(mysqli $conn, int $fid, string $note, int $uid, bool $viewAll): array
{
    $f = hr_row($conn, 'SELECT * FROM portfolio_followups WHERE followup_id = ?', 'i', [$fid]);
    if (!$f || $f['status'] !== 'Open') {
        return hr_result(false, 'That follow-up is already closed.');
    }
    $allowed = $viewAll || (int)$f['owner_user_id'] === $uid || (int)$f['created_by'] === $uid || pf_lead_of($conn, (string)$f['entity_type'], (int)$f['entity_id']) === $uid;
    if (!$allowed) {
        return hr_result(false, 'You cannot close that follow-up.');
    }
    hr_exec($conn, "UPDATE portfolio_followups SET status = 'Done', done_by = ?, done_at = NOW(), done_note = ? WHERE followup_id = ?", 'isi', [$uid, mb_substr(trim($note), 0, 500) ?: null, $fid]);
    if ((int)$f['created_by'] > 0 && (int)$f['created_by'] !== $uid) {
        notify_user((int)$f['created_by'], 'Follow-up done', $f['title'], 'success', $fid, 'portfolio');
    }
    return hr_result(true, 'Follow-up marked done.');
}

function pf_date(string $d): ?string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d ? $d : null;
}
