<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Scoring criteria per opportunity / cohort
|--------------------------------------------------------------------------
| review_criteria rows can be limited to an opportunity (opportunity_id)
| and/or a cohort (cohort_id); both NULL = every application. For a review
| type, an application is scored with the most specific set that exists:
|   1. criteria for its opportunity (with no cohort, or its own cohort), else
|   2. criteria for its cohort (no opportunity), else
|   3. the general criteria.
| Sets are never mixed, so totals and weights stay consistent per programme.
*/

function rcs_ensure_schema(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        foreach (['opportunity_id', 'cohort_id'] as $col) {
            $r = $conn->query("SHOW COLUMNS FROM review_criteria LIKE '{$col}'");
            if ($r && $r->num_rows === 0) {
                $conn->query("ALTER TABLE review_criteria ADD COLUMN {$col} INT NULL DEFAULT NULL, ADD KEY idx_rc_{$col} ({$col})");
            }
        }
        $r = $conn->query("SHOW COLUMNS FROM review_criteria LIKE 'cohort_id'");
        $ok = $r && $r->num_rows === 1;
    } catch (Throwable $e) {
        error_log('[review-criteria-scope] schema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** Opportunity id and cohort id from two form fields ('' or 0 = not limited). @return array{0: ?int, 1: ?int} */
function rcs_pair_from(array $src, string $oppKey, string $cohortKey): array
{
    $o = (int)($src[$oppKey] ?? 0);
    $c = (int)($src[$cohortKey] ?? 0);
    return [$o > 0 ? $o : null, $c > 0 ? $c : null];
}

/** NULL-safe "exactly this scope" condition over review_criteria. */
function rcs_exact_where(?int $opp, ?int $cohort, string $alias = ''): array
{
    $a = $alias !== '' ? $alias . '.' : '';
    return ["{$a}opportunity_id <=> ? AND {$a}cohort_id <=> ?", 'ii', [$opp, $cohort]];
}

/** Opportunities and cohorts for the pickers. */
function rcs_scope_options(mysqli $conn): array
{
    $opps = [];
    $cohorts = [];
    try {
        $r = $conn->query('SELECT opportunity_id, opportunity_title, status FROM application_opportunities ORDER BY opportunity_id DESC');
        while ($r && ($row = $r->fetch_assoc())) {
            $opps[(int)$row['opportunity_id']] = (string)$row['opportunity_title'] . ($row['status'] && $row['status'] !== 'Published' ? ' (' . $row['status'] . ')' : '');
        }
        $t = $conn->query("SHOW TABLES LIKE 'cohorts'");
        if ($t && $t->num_rows > 0) {
            $r = $conn->query('SELECT id, name FROM cohorts ORDER BY id DESC');
            while ($r && ($row = $r->fetch_assoc())) {
                $cohorts[(int)$row['id']] = (string)$row['name'];
            }
        }
    } catch (Throwable $e) {
        error_log('[review-criteria-scope] options: ' . $e->getMessage());
    }
    return ['opps' => $opps, 'cohorts' => $cohorts];
}

function rcs_scope_label(?array $row, array $options): string
{
    $parts = [];
    if (!empty($row['opportunity_id'])) {
        $parts[] = 'Opportunity: ' . ($options['opps'][(int)$row['opportunity_id']] ?? '#' . (int)$row['opportunity_id']);
    }
    if (!empty($row['cohort_id'])) {
        $parts[] = 'Cohort: ' . ($options['cohorts'][(int)$row['cohort_id']] ?? '#' . (int)$row['cohort_id']);
    }
    return $parts ? implode(' | ', $parts) : 'All applications';
}

/**
 * <option>s for an Opportunity or Cohort select. $kind 'opps' | 'cohorts'.
 * $first: [value, label] pairs placed before the list (e.g. ['', 'All']).
 */
function rcs_options_html(array $options, string $kind, string $selected, array $first): string
{
    $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $html = '';
    foreach ($first as [$v, $l]) {
        $html .= '<option value="' . $e($v) . '"' . ((string)$v === $selected ? ' selected' : '') . '>' . $e($l) . '</option>';
    }
    foreach ($options[$kind] ?? [] as $id => $label) {
        $html .= '<option value="' . (int)$id . '"' . ((string)$id === $selected ? ' selected' : '') . '>' . $e($label) . '</option>';
    }
    return $html;
}

/** [opportunity_id, cohort_id] of an application (cohort falls back to the opportunity's). */
function rcs_application_scope(mysqli $conn, int $applicationId): array
{
    static $cache = [];
    if (isset($cache[$applicationId])) {
        return $cache[$applicationId];
    }
    $opp = 0;
    $cohort = 0;
    try {
        $hasA = ($r = $conn->query("SHOW COLUMNS FROM applications LIKE 'cohort_id'")) && $r->num_rows > 0;
        $hasO = ($r = $conn->query("SHOW COLUMNS FROM application_opportunities LIKE 'cohort_id'")) && $r->num_rows > 0;
        $cohortExpr = $hasA && $hasO ? 'COALESCE(a.cohort_id, o.cohort_id, 0)' : ($hasA ? 'COALESCE(a.cohort_id, 0)' : ($hasO ? 'COALESCE(o.cohort_id, 0)' : '0'));
        $st = $conn->prepare("SELECT a.opportunity_id, {$cohortExpr} AS cohort_id FROM applications a
            LEFT JOIN application_opportunities o ON o.opportunity_id = a.opportunity_id WHERE a.application_id = ?");
        if ($st) {
            $st->bind_param('i', $applicationId);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            $opp = (int)($row['opportunity_id'] ?? 0);
            $cohort = (int)($row['cohort_id'] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('[review-criteria-scope] application scope: ' . $e->getMessage());
    }
    return $cache[$applicationId] = [$opp, $cohort];
}

/**
 * Active criteria of a review type for one application (most specific set).
 * $columns: SELECT list over review_criteria. Returns rows.
 */
function rcs_criteria_for(mysqli $conn, int $reviewTypeId, int $applicationId, string $columns = '*'): array
{
    $fetch = static function (string $where, string $types, array $params) use ($conn, $columns, $reviewTypeId): array {
        $st = $conn->prepare("SELECT {$columns} FROM review_criteria WHERE is_active = 1 AND review_type_id = ? AND {$where} ORDER BY category ASC, criteria_id ASC");
        if (!$st) {
            return [];
        }
        $st->bind_param('i' . $types, ...array_merge([$reviewTypeId], $params));
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    };
    if (!rcs_ensure_schema($conn)) {
        return $fetch('1 = 1', '', []);
    }
    [$opp, $cohort] = rcs_application_scope($conn, $applicationId);
    if ($opp > 0 && ($rows = $fetch('opportunity_id = ? AND (cohort_id IS NULL OR cohort_id = ?)', 'ii', [$opp, $cohort]))) {
        return $rows;
    }
    if ($cohort > 0 && ($rows = $fetch('opportunity_id IS NULL AND cohort_id = ?', 'i', [$cohort]))) {
        return $rows;
    }
    return $fetch('opportunity_id IS NULL AND cohort_id IS NULL', '', []);
}
