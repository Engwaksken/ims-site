<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Org chart: who reports to whom
|--------------------------------------------------------------------------
| Built from the Supervisor on each employee profile (set on Users or HR
| Operations); there is nothing to keep up to date by hand. For someone with
| no supervisor the head of their department is used, and a department head
| with no supervisor goes under the Executive Director. Anyone still without
| a place is listed under the chart instead of being guessed.
*/

require_once __DIR__ . '/hr.php';
require_once __DIR__ . '/departments.php';
require_once __DIR__ . '/kpi-privacy.php';

/** Active staff and the Board Chair: user_id => [id, name, title, department, department_id, supervisor_id, top]. top: 2 chair, 1 Executive Director, 0. */
function org_people(mysqli $conn): array
{
    $roles = hr_staff_roles($conn);
    $ed = array_map('mb_strtolower', kpi_ed_roles($conn));
    $rows = $roles ? hr_rows(
        $conn,
        'SELECT u.user_id, COALESCE(NULLIF(ed.full_name, \'\'), u.full_name) AS name, u.role, ed.job_title, ed.department_id, ed.supervisor_id, d.department_name
           FROM users u
           LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = u.user_id)
           LEFT JOIN departments d ON d.department_id = ed.department_id
          WHERE u.is_active = 1 AND u.role IN (' . implode(',', array_fill(0, count($roles), '?')) . ')
          ORDER BY name',
        str_repeat('s', count($roles)),
        $roles
    ) : [];

    $people = [];
    foreach ($rows as $r) {
        $id = (int)$r['user_id'];
        $people[$id] = [
            'id' => $id, 'name' => (string)$r['name'], 'title' => trim((string)$r['job_title']) ?: (string)$r['role'],
            'department' => (string)$r['department_name'], 'department_id' => (int)$r['department_id'],
            'supervisor_id' => (int)$r['supervisor_id'], 'top' => in_array(mb_strtolower((string)$r['role']), $ed, true) ? 1 : 0,
        ];
    }
    foreach (board_chairs($conn) as $r) {
        $id = (int)$r['user_id'];
        $people[$id] = ['id' => $id, 'name' => (string)$r['full_name'], 'title' => 'Board Chair', 'department' => '', 'department_id' => 0, 'supervisor_id' => 0, 'top' => 2];
    }
    return $people;
}

/**
 * Place everyone. $heads: department_id => user_id of its head.
 * Returns [children: parent id => ids, roots: ids shown as trees, unplaced: ids].
 */
function org_build(array $people, array $heads): array
{
    $first = static function (int $top) use ($people): int {
        foreach ($people as $id => $p) {
            if ($p['top'] === $top) return $id;
        }
        return 0;
    };
    $chair = $first(2);
    $director = $first(1);

    $parent = [];
    foreach ($people as $id => $p) {
        $sup = $p['supervisor_id'];
        $head = (int)($heads[$p['department_id']] ?? 0);
        $parent[$id] = match (true) {
            $p['top'] === 2 => 0,
            $p['top'] === 1 => $chair,
            $sup !== $id && isset($people[$sup]) => $sup,
            $head !== $id && isset($people[$head]) => $head,
            in_array($id, $heads, true) => $director,
            default => 0,
        };
    }

    // Two people who supervise each other (at any distance): cut the loop.
    foreach (array_keys($people) as $id) {
        $seen = [];
        for ($at = $id; $at !== 0; $at = $parent[$at]) {
            if (isset($seen[$at])) {
                $parent[$at] = 0;
                break;
            }
            $seen[$at] = true;
        }
    }

    $children = [];
    foreach ($parent as $id => $up) {
        if ($up !== 0) $children[$up][] = $id;
    }
    $roots = $unplaced = [];
    foreach ($people as $id => $p) {
        if ($parent[$id] !== 0) continue;
        if ($p['top'] > 0 || isset($children[$id])) $roots[] = $id;
        else $unplaced[] = $id;
    }
    usort($roots, fn($a, $b) => $people[$b]['top'] <=> $people[$a]['top']);

    return ['children' => $children, 'roots' => $roots, 'unplaced' => $unplaced];
}
