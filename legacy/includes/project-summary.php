<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Project / program summary: figures per project, rates and pie charts
|--------------------------------------------------------------------------
| Used by projects.php (?view=summary, ?export=summary&format=pdf|csv).
| $kind 'project' or 'program' picks the tables, so programs can reuse it.
| For each project / program in the list the page already loaded:
|   participants  project_beneficiaries / programs_beneficiaries (gender, PWD)
|   events        hub_events.project_id / program_id, not cancelled, with
|                 their registrations (attended / registered)
|   applications  sent applications of opportunities linked to it
| Charts are drawn by includes/event-summary.php (evs_*).
*/

require_once __DIR__ . '/event-summary.php';

if (!function_exists('prs_keys')) {

    /** [id column on the list rows, name column, link table, link column, events / opportunities column]. */
    function prs_keys(string $kind): array
    {
        return $kind === 'program'
            ? ['id', 'program_name', 'programs_beneficiaries', 'program_id', 'program_id']
            : ['project_id', 'project_name', 'project_beneficiaries', 'project_id', 'project_id'];
    }

    /** Rows of a query, [] when it fails (a missing table must not break the page). */
    function prs_rows(mysqli $conn, string $sql): array
    {
        try {
            $res = $conn->query($sql);
            return $res instanceof mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : [];
        } catch (Throwable $e) {
            error_log('project-summary: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Figures per project / program id:
     * participants, female, male, pwd, events, registered, attended, applications.
     * Also returns '_people' => beneficiary_id => [gender, is_pwd] (distinct people).
     */
    function prs_collect(mysqli $conn, string $kind, array $items): array
    {
        [$idCol, , $linkTable, $linkCol, $evCol] = prs_keys($kind);
        $ids = array_values(array_unique(array_filter(array_map(static fn($r) => (int)($r[$idCol] ?? 0), $items))));
        $out = ['_people' => []];
        foreach ($ids as $id) {
            $out[$id] = ['participants' => 0, 'female' => 0, 'male' => 0, 'pwd' => 0, 'events' => 0, 'registered' => 0, 'attended' => 0, 'applications' => 0];
        }
        if (!$ids) {
            return $out;
        }
        $in = implode(',', $ids);

        foreach (prs_rows($conn, "SELECT DISTINCT l.`{$linkCol}` AS sid, b.beneficiary_id, b.gender, b.is_pwd
                FROM `{$linkTable}` l JOIN beneficiaries b ON b.beneficiary_id = l.beneficiary_id
                WHERE l.`{$linkCol}` IN ({$in})") as $r) {
            $sid = (int)$r['sid'];
            $g = strtolower(trim((string)$r['gender']));
            $out[$sid]['participants']++;
            $out[$sid]['female'] += $g === 'female' ? 1 : 0;
            $out[$sid]['male'] += $g === 'male' ? 1 : 0;
            $out[$sid]['pwd'] += !empty($r['is_pwd']) ? 1 : 0;
            $out['_people'][(int)$r['beneficiary_id']] = ['gender' => $g, 'pwd' => !empty($r['is_pwd'])];
        }

        foreach (prs_rows($conn, "SELECT e.`{$evCol}` AS sid, COUNT(DISTINCT e.event_id) AS events,
                    SUM(r.registration_id IS NOT NULL AND r.registration_status <> 'Cancelled') AS registered,
                    SUM(r.registration_status = 'Attended') AS attended
                FROM hub_events e LEFT JOIN event_registrations r ON r.event_id = e.event_id
                WHERE e.`{$evCol}` IN ({$in}) AND COALESCE(e.event_status, '') <> 'Cancelled'
                GROUP BY e.`{$evCol}`") as $r) {
            $sid = (int)$r['sid'];
            $out[$sid]['events'] = (int)$r['events'];
            $out[$sid]['registered'] = (int)$r['registered'];
            $out[$sid]['attended'] = (int)$r['attended'];
        }

        foreach (prs_rows($conn, "SELECT o.`{$evCol}` AS sid, COUNT(*) AS n
                FROM applications a JOIN application_opportunities o ON o.opportunity_id = a.opportunity_id
                WHERE o.`{$evCol}` IN ({$in}) AND COALESCE(a.status, '') <> 'Draft'
                GROUP BY o.`{$evCol}`") as $r) {
            $out[(int)$r['sid']]['applications'] = (int)$r['n'];
        }

        foreach ($ids as $id) {
            $f = &$out[$id];
            $f['female_pct'] = evs_pct($f['female'], $f['participants']);
            $f['attended_pct'] = evs_pct($f['attended'], $f['registered']);
            unset($f);
        }
        return $out;
    }

    /** currency => total budget of the listed items, largest first. */
    function prs_budget_parts(array $items): array
    {
        $sum = [];
        foreach ($items as $r) {
            $cur = trim((string)($r['currency'] ?? '')) ?: 'UGX';
            $sum[$cur] = ($sum[$cur] ?? 0) + (float)($r['budget'] ?? 0);
        }
        arsort($sum);
        return $sum;
    }

    /** "UGX 12,000,000 | USD 50,000" for the budgets of the listed items. */
    function prs_budget_text(array $items): string
    {
        $sum = prs_budget_parts($items);
        return implode(' | ', array_map(static fn($c, $v) => $c . ' ' . number_format($v), array_keys($sum), $sum)) ?: '-';
    }

    /** Overview figures for the listed items. */
    function prs_totals(array $items, array $data): array
    {
        $t = ['items' => count($items), 'ongoing' => 0, 'events' => 0, 'registered' => 0, 'attended' => 0, 'applications' => 0];
        foreach ($items as $r) {
            $t['ongoing'] += ($r['status'] ?? '') === 'Ongoing' ? 1 : 0;
        }
        foreach ($data as $id => $f) {
            if ($id === '_people') {
                continue;
            }
            foreach (['events', 'registered', 'attended', 'applications'] as $k) {
                $t[$k] += $f[$k];
            }
        }
        $people = $data['_people'] ?? [];
        $t['participants'] = count($people);
        $t['female'] = count(array_filter($people, static fn($p) => $p['gender'] === 'female'));
        $t['male'] = count(array_filter($people, static fn($p) => $p['gender'] === 'male'));
        $t['pwd'] = count(array_filter($people, static fn($p) => $p['pwd']));
        $t['female_pct'] = evs_pct($t['female'], $t['participants']);
        $t['pwd_pct'] = evs_pct($t['pwd'], $t['participants']);
        $t['attended_pct'] = evs_pct($t['attended'], $t['registered']);
        $t['budget'] = prs_budget_text($items);
        $t['budget_parts'] = prs_budget_parts($items);
        return $t;
    }

    /** Pie charts (evs_charts() shape). */
    function prs_charts(string $kind, array $items, array $data): array
    {
        [$idCol, $nameCol] = prs_keys($kind);
        $label = $kind === 'program' ? 'Programs' : 'Projects';
        $n = count($items);
        $status = [];
        $donor = [];
        $sector = [];
        $participants = [];
        $budget = [];
        $currencies = [];
        foreach ($items as $r) {
            $st = trim((string)($r['status'] ?? '')) ?: 'Not set';
            $status[$st] = ($status[$st] ?? 0) + 1;
            $d = trim((string)($r['donor_name'] ?? '')) ?: 'No donor';
            $donor[$d] = ($donor[$d] ?? 0) + 1;
            $s = trim((string)($r['value_chain'] ?? ''));
            if ($s !== '') {
                $sector[$s] = ($sector[$s] ?? 0) + 1;
            }
            $name = trim((string)($r[$nameCol] ?? '')) ?: ('#' . (int)$r[$idCol]);
            $participants[$name] = ($participants[$name] ?? 0) + (int)($data[(int)$r[$idCol]]['participants'] ?? 0);
            $cur = trim((string)($r['currency'] ?? '')) ?: 'UGX';
            $currencies[$cur] = ($currencies[$cur] ?? 0) + 1;
        }
        // Budgets are only comparable in one currency: use the most common one.
        arsort($currencies);
        $mainCur = (string)(array_key_first($currencies) ?? 'UGX');
        foreach ($items as $r) {
            if ((trim((string)($r['currency'] ?? '')) ?: 'UGX') === $mainCur && (float)($r['budget'] ?? 0) > 0) {
                $name = trim((string)($r[$nameCol] ?? '')) ?: ('#' . (int)$r[$idCol]);
                $budget[$name] = ($budget[$name] ?? 0) + (int)round((float)$r['budget']);
            }
        }
        $order = ['Ongoing', 'Pending', 'Completed', 'Cancelled'];
        uksort($status, static fn($x, $y) => ((array_search($x, $order, true) === false ? 9 : array_search($x, $order, true)) <=> (array_search($y, $order, true) === false ? 9 : array_search($y, $order, true))) ?: strcmp($x, $y));

        $people = $data['_people'] ?? [];
        $pn = count($people);
        $gender = ['Female' => 0, 'Male' => 0, 'Other / not stated' => 0];
        $pwd = ['No disability' => 0, 'With a disability' => 0];
        foreach ($people as $p) {
            $gender[$p['gender'] === 'female' ? 'Female' : ($p['gender'] === 'male' ? 'Male' : 'Other / not stated')]++;
            $pwd[$p['pwd'] ? 'With a disability' : 'No disability']++;
        }
        if ($gender['Other / not stated'] === 0) {
            unset($gender['Other / not stated']);
        }
        $t = prs_totals($items, $data);
        $charts = [
            'Status' => ['slices' => evs_slices($status), 'total' => $n, 'note' => $label],
            'Donor' => ['slices' => evs_slices(evs_top($donor, 5)), 'total' => $n, 'note' => $label . ', top 5'],
        ];
        if ($sector) {
            $charts['Value chain / sector'] = ['slices' => evs_slices(evs_top($sector, 5)), 'total' => array_sum($sector), 'note' => $label . ' with a sector'];
        }
        $budgetTotal = array_sum($budget);
        $charts += [
            'Budget share (' . $mainCur . ')' => ['slices' => evs_slices(evs_top($budget, 5)), 'total' => $budgetTotal, 'note' => $label . ' budgeted in ' . $mainCur],
            'Participants by ' . strtolower(rtrim($label, 's')) => ['slices' => evs_slices(evs_top(array_filter($participants), 5)), 'total' => array_sum($participants), 'note' => 'Participant places, top 5'],
            'Participant gender' => ['slices' => evs_slices($gender), 'total' => $pn, 'note' => 'Distinct participants'],
            'Participants with a disability' => ['slices' => evs_slices($pwd), 'total' => $pn, 'note' => 'Distinct participants'],
            'Event attendance' => ['slices' => evs_slices(['Attended' => $t['attended'], 'Did not attend / awaiting' => max(0, $t['registered'] - $t['attended'])]), 'total' => $t['registered'], 'note' => 'Event registrations'],
        ];
        return $charts;
    }
}
