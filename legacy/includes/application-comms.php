<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Application decision communications: policy, approvals and release gate
|--------------------------------------------------------------------------
| Internal screening and external communication are separate processes.
| Changing an application's status (Shortlisted, Waitlisted, Accepted,
| Rejected) is an INTERNAL recommendation. Applicants only learn an outcome
| when a communication batch for it has gone through this module:
|
|   1. Policy      app_comm_policies, one row per application scope (the
|                  opportunity). No row, comms disabled, no closing instant
|                  or an unfinalised screening = blocked (fail closed).
|   2. Batch       app_comm_batches: one outcome, subject and body, plus an
|                  immutable recipient snapshot (app_comm_recipients). Any
|                  edit makes a new revision (content_hash) and voids every
|                  approval and release of the old one.
|   3. Approvals   app_comm_approvals: N distinct selection approvers, then
|                  M distinct communications approvers, all bound to the
|                  content_hash. Nobody fills two slots; the preparer fills none.
|   4. Release     explicit, by a holder of applications.comms_release, only
|                  when acg_evaluate() finds no blocking reason. Nothing is
|                  ever sent just because a deadline passed or approvals
|                  completed.
|   5. Dispatch    per recipient: claim the row atomically, re-run the gate,
|                  re-validate the recipient, then hand to the mail provider.
|                  A row left in 'sending' (crash/timeout) is never resent
|                  automatically: staff reconcile it.
|
| The scope is the opportunity (application_opportunities), which every
| application has whatever its program, project or cohort; a cohort is
| optional. A new opportunity has no policy row and so starts blocked.
|
| The same gate decides what applicants SEE: acg_public_status() shows a
| decision status only after it was delivered (application_status_emails
| ledger, which also holds outcomes emailed before this module existed).
*/

const ACG_DECISION_STATUSES = ['Shortlisted', 'Waitlisted', 'Accepted', 'Rejected'];
const ACG_DEFAULT_SELECTION_APPROVALS = 2;
const ACG_DEFAULT_COMMS_APPROVALS = 1;
const ACG_DEFAULT_TIMEZONE = 'Africa/Kampala';
/** A recipient row in 'sending' longer than this needs reconciliation. */
const ACG_STALE_SENDING_SECONDS = 600;

/* ============================================================
   PURE HELPERS (no database; unit-tested)
============================================================ */

function acg_is_decision_status(string $status): bool
{
    return in_array($status, ACG_DECISION_STATUSES, true);
}

function acg_tz(?string $name): DateTimeZone
{
    try {
        return new DateTimeZone($name !== null && $name !== '' ? $name : ACG_DEFAULT_TIMEZONE);
    } catch (Throwable) {
        return new DateTimeZone(ACG_DEFAULT_TIMEZONE);
    }
}

/**
 * The instant (UTC) after which decisions may be communicated, or null when
 * none can be determined (rolling intake without a configured cutoff).
 * The opportunity accepts submissions through its whole deadline DAY
 * (deadline >= CURDATE()), so the window closes at the end of that day in the
 * scope's timezone. An explicit release cutoff (policy.closing_at, UTC) can
 * only make it later, never earlier.
 */
function acg_effective_close(?array $policy, array $opp): ?DateTimeImmutable
{
    $utc = new DateTimeZone('UTC');
    $candidates = [];

    $deadline = trim((string)($opp['deadline'] ?? ''));
    if ($deadline !== '' && $deadline !== '0000-00-00' && preg_match('/^\d{4}-\d{2}-\d{2}/', $deadline)) {
        $tz = acg_tz($policy['timezone'] ?? null);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', substr($deadline, 0, 10), $tz);
        if ($end) {
            $candidates[] = $end->modify('+1 day')->setTimezone($utc);
        }
    }

    $cutoff = trim((string)($policy['closing_at'] ?? ''));
    if ($cutoff !== '') {
        try {
            $candidates[] = new DateTimeImmutable($cutoff, $utc);
        } catch (Throwable) {
            return null; // unreadable cutoff: fail closed
        }
    }

    if (!$candidates) {
        return null;
    }
    return max($candidates);
}

/** What screening finalisation is bound to: any change re-locks release. */
function acg_window_fingerprint(?array $policy, array $opp): string
{
    return sha1(implode('|', [
        substr(trim((string)($opp['deadline'] ?? '')), 0, 10),
        trim((string)($policy['closing_at'] ?? '')),
        trim((string)($policy['timezone'] ?? ACG_DEFAULT_TIMEZONE)),
    ]));
}

/**
 * Revision hash of exactly what is approved: outcome, channel, subject, body
 * and the recipient snapshot (application, email, status).
 *
 * @param array<int, array{application_id:int|string, email:string, snapshot_status:string}> $recipients
 */
function acg_content_hash(array $batch, array $recipients): string
{
    $rows = [];
    foreach ($recipients as $r) {
        if (($r['excluded'] ?? 0)) {
            continue;
        }
        $rows[] = (int)$r['application_id'] . ':' . strtolower(trim((string)$r['email'])) . ':' . (string)$r['snapshot_status'];
    }
    sort($rows, SORT_STRING);
    return hash('sha256', json_encode([
        'outcome' => (string)($batch['outcome_status'] ?? ''),
        'channel' => (string)($batch['channel'] ?? 'email'),
        'subject' => (string)($batch['subject'] ?? ''),
        'body'    => (string)($batch['body'] ?? ''),
        'to'      => $rows,
    ], JSON_UNESCAPED_UNICODE));
}

/**
 * Who validly approved the current revision.
 * Selection slots are filled first; an approver counted there cannot also
 * fill a communications slot. The preparer fills no slot. A 'returned'
 * decision on the current revision blocks everything until resubmitted.
 *
 * @return array{selection:int[], comms:int[], returned:bool}
 */
function acg_count_approvals(array $approvals, string $currentHash, int $preparerId): array
{
    $selection = [];
    $comms = [];
    $returned = false;
    foreach ($approvals as $a) {
        if ((string)$a['content_hash'] !== $currentHash) {
            continue;
        }
        if (($a['decision'] ?? '') === 'returned') {
            $returned = true;
            continue;
        }
        $who = (int)$a['approver_id'];
        if ($who <= 0 || $who === $preparerId) {
            continue;
        }
        if (($a['kind'] ?? '') === 'selection') {
            $selection[$who] = $who;
        }
    }
    foreach ($approvals as $a) {
        if ((string)$a['content_hash'] !== $currentHash || ($a['decision'] ?? '') !== 'approved' || ($a['kind'] ?? '') !== 'communication') {
            continue;
        }
        $who = (int)$a['approver_id'];
        if ($who <= 0 || $who === $preparerId || isset($selection[$who])) {
            continue;
        }
        $comms[$who] = $who;
    }
    return ['selection' => array_values($selection), 'comms' => array_values($comms), 'returned' => $returned];
}

/**
 * Why a recipient may not receive the batch now, or null when valid.
 * $current is the live application row (application_id, opportunity_id,
 * status, email) or null when it no longer exists.
 */
function acg_recipient_problem(array $recipient, ?array $current, int $opportunityId): ?string
{
    if ($current === null) {
        return 'Application no longer exists.';
    }
    if ((int)$current['opportunity_id'] !== $opportunityId) {
        return 'Application belongs to another opportunity.';
    }
    if ((string)$current['status'] !== (string)$recipient['snapshot_status']) {
        return 'Status changed to "' . (string)$current['status'] . '" after approval.';
    }
    $email = trim((string)$recipient['email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'No valid email address.';
    }
    if (strcasecmp($email, trim((string)($current['email'] ?? ''))) !== 0) {
        return 'Email address changed after approval.';
    }
    return null;
}

/**
 * THE GATE. Returns every reason the batch may not be released (mode
 * 'release') or delivered (mode 'dispatch') now; an empty list means allowed.
 *
 * $in keys: policy (?array), opp (array), batch (?array), current_hash
 * (string), approvals (array), now (DateTimeImmutable), actor_can_release
 * (bool, release mode), mode ('release'|'dispatch'|'status').
 *
 * @return string[]
 */
function acg_evaluate(array $in): array
{
    $reasons = [];
    $policy = $in['policy'] ?? null;
    $opp = $in['opp'] ?? [];
    $batch = $in['batch'] ?? null;
    $mode = (string)($in['mode'] ?? 'release');
    /** @var DateTimeImmutable $now */
    $now = ($in['now'] ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));

    if (!$policy) {
        $reasons[] = 'No communication policy has been set up for this opportunity.';
    } elseif (empty($policy['comms_enabled'])) {
        $reasons[] = 'Decision communication is switched off for this opportunity.';
    }

    $close = acg_effective_close($policy, $opp);
    if ($close === null) {
        $reasons[] = 'No closing date or release cutoff is set (rolling or undated applications need an authorised cutoff).';
    } elseif ($now < $close) {
        $reasons[] = 'The application window is still open until '
            . $close->setTimezone(acg_tz($policy['timezone'] ?? null))->format('d M Y, H:i T') . '.';
    }
    if (in_array((string)($opp['status'] ?? ''), ['Draft', ''], true)) {
        $reasons[] = 'The opportunity is not published.';
    }

    if ($policy) {
        $finalAt = trim((string)($policy['screening_finalized_at'] ?? ''));
        if ($finalAt === '') {
            $reasons[] = 'Screening has not been confirmed as finished.';
        } elseif ((string)($policy['finalized_fingerprint'] ?? '') !== acg_window_fingerprint($policy, $opp)) {
            $reasons[] = 'The deadline or cutoff changed after screening was confirmed finished; confirm it again.';
        } elseif ($close !== null && new DateTimeImmutable($finalAt, new DateTimeZone('UTC')) < $close) {
            $reasons[] = 'Screening was confirmed finished before the window closed; confirm it again.';
        }
    }

    if ($mode === 'status') {
        return $reasons;
    }

    if (!$batch) {
        $reasons[] = 'Communication not found.';
        return $reasons;
    }

    $status = (string)$batch['status'];
    $hash = (string)($in['current_hash'] ?? '');
    if ($status === 'cancelled') {
        $reasons[] = 'This communication was cancelled.';
    } elseif ($mode === 'release' && $status !== 'approved') {
        $reasons[] = 'This communication is not fully approved (status: ' . $status . ').';
    } elseif ($mode === 'dispatch' && !in_array($status, ['released', 'sending', 'partially_sent'], true)) {
        $reasons[] = 'This communication has not been released.';
    }
    if ($hash === '' || (string)$batch['content_hash'] !== $hash) {
        $reasons[] = 'The content or recipients changed since this revision was recorded.';
    }

    $count = acg_count_approvals((array)($in['approvals'] ?? []), $hash, (int)$batch['prepared_by']);
    $needSel = max(1, (int)($policy['required_selection_approvals'] ?? ACG_DEFAULT_SELECTION_APPROVALS));
    $needCom = max(1, (int)($policy['required_comms_approvals'] ?? ACG_DEFAULT_COMMS_APPROVALS));
    if ($count['returned']) {
        $reasons[] = 'An approver returned this revision for correction.';
    }
    if (count($count['selection']) < $needSel) {
        $reasons[] = 'Selection approvals: ' . count($count['selection']) . " of {$needSel} distinct approvers.";
    }
    if (count($count['comms']) < $needCom) {
        $reasons[] = 'Communications approvals: ' . count($count['comms']) . " of {$needCom} independent approvers.";
    }

    if ($mode === 'release' && empty($in['actor_can_release'])) {
        $reasons[] = 'You are not authorised to release decision communications.';
    }
    if ($mode === 'dispatch') {
        if ((int)($batch['released_by'] ?? 0) <= 0 || (string)($batch['released_hash'] ?? '') !== $hash) {
            $reasons[] = 'There is no valid release authorisation for this revision.';
        }
    }

    return $reasons;
}

/** Plain-text template -> safe HTML paragraphs with placeholders filled. */
function acg_fill(string $template, array $vars, bool $html): string
{
    $map = [];
    foreach ($vars as $k => $v) {
        $map['{' . $k . '}'] = $html ? htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : (string)$v;
    }
    if (!$html) {
        return strtr($template, $map);
    }
    $escaped = htmlspecialchars($template, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Placeholders survive escaping unchanged ({ and } are not escaped).
    $filled = strtr($escaped, $map);
    $paras = preg_split('/\R{2,}/', trim($filled)) ?: [];
    return implode("\n", array_map(static fn($p) => '<p>' . nl2br($p) . '</p>', $paras));
}

/** Professional default wording per outcome (editable per batch). */
function acg_default_template(string $outcome): array
{
    return match ($outcome) {
        'Shortlisted' => [
            'Your application has been shortlisted: {opportunity}',
            "Dear {name},\n\nThank you for applying for {opportunity}. We are pleased to tell you that your application has been shortlisted for the next stage of our selection process.\n\nThis is not yet a final decision. We will contact you shortly about the next steps.",
        ],
        'Waitlisted' => [
            'Update on your application: {opportunity}',
            "Dear {name},\n\nThank you for applying for {opportunity}. Your application was strong, but we are not able to offer a place straight away. It has been placed on our waiting list, and we will contact you if a place becomes available.",
        ],
        'Accepted' => [
            'Congratulations: your application for {opportunity}',
            "Dear {name},\n\nWe are delighted to tell you that your application for {opportunity} has been successful.\n\nA member of our team will contact you soon about onboarding and next steps.",
        ],
        'Rejected' => [
            'Update on your application: {opportunity}',
            "Dear {name},\n\nThank you for applying for {opportunity} and for the time and effort you put into your application.\n\nWe received many strong applications and, after careful consideration, we are sorry to tell you that we are unable to offer you a place on this occasion. We encourage you to apply for future opportunities.",
        ],
        default => ['Update on your application: {opportunity}', "Dear {name},\n\n"],
    };
}

/* ============================================================
   SCHEMA
============================================================ */

function acg_ensure_schema(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    $sql = [
        "CREATE TABLE IF NOT EXISTS app_comm_policies (
            opportunity_id INT NOT NULL PRIMARY KEY,
            comms_enabled TINYINT(1) NOT NULL DEFAULT 0,
            required_selection_approvals TINYINT UNSIGNED NOT NULL DEFAULT 2,
            required_comms_approvals TINYINT UNSIGNED NOT NULL DEFAULT 1,
            timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Kampala',
            closing_at DATETIME NULL COMMENT 'UTC release cutoff; required for undated/rolling intakes',
            screening_finalized_at DATETIME NULL COMMENT 'UTC',
            screening_finalized_by INT NULL,
            finalized_fingerprint CHAR(40) NULL,
            updated_by INT NULL,
            updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS app_comm_batches (
            batch_id INT AUTO_INCREMENT PRIMARY KEY,
            opportunity_id INT NOT NULL,
            outcome_status VARCHAR(50) NOT NULL,
            channel VARCHAR(20) NOT NULL DEFAULT 'email',
            subject VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'draft',
            revision INT NOT NULL DEFAULT 1,
            content_hash CHAR(64) NOT NULL,
            prepared_by INT NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            return_reason TEXT NULL,
            released_by INT NULL,
            released_at DATETIME NULL,
            released_hash CHAR(64) NULL,
            cancelled_by INT NULL,
            cancelled_at DATETIME NULL,
            KEY idx_acb_opp (opportunity_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS app_comm_recipients (
            recipient_id INT AUTO_INCREMENT PRIMARY KEY,
            batch_id INT NOT NULL,
            application_id INT NOT NULL,
            email VARCHAR(255) NOT NULL,
            contact_name VARCHAR(255) NULL,
            snapshot_status VARCHAR(50) NOT NULL,
            excluded TINYINT(1) NOT NULL DEFAULT 0,
            delivery_status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts INT NOT NULL DEFAULT 0,
            last_error VARCHAR(500) NULL,
            claimed_at DATETIME NULL,
            sent_at DATETIME NULL,
            UNIQUE KEY uq_acr_batch_app (batch_id, application_id),
            KEY idx_acr_app (application_id),
            KEY idx_acr_delivery (batch_id, delivery_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS app_comm_approvals (
            approval_id INT AUTO_INCREMENT PRIMARY KEY,
            batch_id INT NOT NULL,
            content_hash CHAR(64) NOT NULL,
            kind VARCHAR(20) NOT NULL,
            approver_id INT NOT NULL,
            decision VARCHAR(20) NOT NULL,
            reason TEXT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_aca_once (batch_id, content_hash, approver_id),
            KEY idx_aca_batch (batch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS app_comm_audit (
            audit_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            opportunity_id INT NULL,
            batch_id INT NULL,
            application_id INT NULL,
            actor_id INT NULL,
            event VARCHAR(60) NOT NULL,
            details TEXT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_acau_opp (opportunity_id, created_at),
            KEY idx_acau_batch (batch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    try {
        foreach ($sql as $q) {
            if (!$conn->query($q)) {
                error_log('[application-comms] schema: ' . $conn->error);
                return $ok = false;
            }
        }
        // The delivered-outcome ledger (also used by acg_public_status).
        require_once __DIR__ . '/application-status-emails.php';
        $ok = appstatus_ensure_schema($conn);
    } catch (Throwable $e) {
        error_log('[application-comms] schema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/* ============================================================
   DATA ACCESS
============================================================ */

function acg_now_utc(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function acg_utc_sql(?DateTimeImmutable $t = null): string
{
    return ($t ?? acg_now_utc())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function acg_audit(mysqli $conn, string $event, ?int $actorId, ?int $opportunityId = null, ?int $batchId = null, ?int $applicationId = null, array $details = []): void
{
    try {
        $stmt = $conn->prepare('INSERT INTO app_comm_audit (opportunity_id, batch_id, application_id, actor_id, event, details, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        if (!$stmt) {
            error_log('[application-comms] audit: ' . $conn->error);
            return;
        }
        $json = $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null;
        $at = acg_utc_sql();
        $stmt->bind_param('iiiisss', $opportunityId, $batchId, $applicationId, $actorId, $event, $json, $at);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('[application-comms] audit: ' . $e->getMessage());
    }
}

function acg_fetch_one(mysqli $conn, string $sql, string $types, array $params): ?array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('[application-comms] ' . $conn->error);
        return null;
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function acg_fetch_all(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('[application-comms] ' . $conn->error);
        return [];
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function acg_exec(mysqli $conn, string $sql, string $types = '', array $params = []): int
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException($conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException($err);
    }
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n;
}

function acg_opportunity(mysqli $conn, int $opportunityId): ?array
{
    return acg_fetch_one($conn, 'SELECT opportunity_id, opportunity_title, deadline, status FROM application_opportunities WHERE opportunity_id = ?', 'i', [$opportunityId]);
}

function acg_policy(mysqli $conn, int $opportunityId): ?array
{
    return acg_fetch_one($conn, 'SELECT * FROM app_comm_policies WHERE opportunity_id = ?', 'i', [$opportunityId]);
}

function acg_batch(mysqli $conn, int $batchId): ?array
{
    return acg_fetch_one($conn, 'SELECT * FROM app_comm_batches WHERE batch_id = ?', 'i', [$batchId]);
}

function acg_recipients(mysqli $conn, int $batchId): array
{
    return acg_fetch_all($conn, 'SELECT * FROM app_comm_recipients WHERE batch_id = ? ORDER BY contact_name, application_id', 'i', [$batchId]);
}

function acg_approvals(mysqli $conn, int $batchId): array
{
    return acg_fetch_all($conn, 'SELECT * FROM app_comm_approvals WHERE batch_id = ? ORDER BY created_at', 'i', [$batchId]);
}

/** Live applicant contact + status for the given application ids. */
function acg_live_applications(mysqli $conn, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($x) => $x > 0)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = acg_fetch_all($conn, "
        SELECT a.application_id, a.opportunity_id, a.status, a.startup_name,
               COALESCE(NULLIF(TRIM(a.email), ''), u.email, '') AS email,
               COALESCE(NULLIF(TRIM(a.contact_person), ''), u.full_name, a.startup_name) AS contact_name
        FROM applications a
        LEFT JOIN users u ON u.user_id = a.submitted_by
        WHERE a.application_id IN ({$in})", str_repeat('i', count($ids)), $ids);
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['application_id']] = $r;
    }
    return $out;
}

/** Current hash of a batch from its stored content and recipients. */
function acg_current_hash(mysqli $conn, array $batch): string
{
    return acg_content_hash($batch, acg_recipients($conn, (int)$batch['batch_id']));
}

/**
 * Gate check for a stored batch. mode: release | dispatch.
 * @return string[] blocking reasons
 */
function acg_gate(mysqli $conn, int $batchId, string $mode, bool $actorCanRelease = false): array
{
    $batch = acg_batch($conn, $batchId);
    if (!$batch) {
        return ['Communication not found.'];
    }
    $oppId = (int)$batch['opportunity_id'];
    $opp = acg_opportunity($conn, $oppId);
    if (!$opp) {
        return ['Opportunity not found.'];
    }
    return acg_evaluate([
        'policy' => acg_policy($conn, $oppId),
        'opp' => $opp,
        'batch' => $batch,
        'current_hash' => acg_current_hash($conn, $batch),
        'approvals' => acg_approvals($conn, $batchId),
        'now' => acg_now_utc(),
        'actor_can_release' => $actorCanRelease,
        'mode' => $mode,
    ]);
}

/** Lock state for an opportunity (no batch): blocking reasons. */
function acg_scope_lock(mysqli $conn, int $opportunityId): array
{
    $opp = acg_opportunity($conn, $opportunityId);
    if (!$opp) {
        return ['Opportunity not found.'];
    }
    return acg_evaluate(['policy' => acg_policy($conn, $opportunityId), 'opp' => $opp, 'mode' => 'status', 'now' => acg_now_utc()]);
}

/* ============================================================
   APPLICANT-FACING STATUS
============================================================ */

/**
 * The status an applicant may see. A decision status is shown only once it
 * has been delivered to them (ledger); until then they see the last
 * delivered outcome, or "Under Review".
 */
function acg_public_status(string $internalStatus, ?string $deliveredStatus): string
{
    $internalStatus = trim($internalStatus);
    if (!acg_is_decision_status($internalStatus)) {
        return $internalStatus === '' ? 'Draft' : $internalStatus;
    }
    if ($deliveredStatus !== null && $deliveredStatus !== '' && acg_is_decision_status($deliveredStatus)) {
        return $deliveredStatus;
    }
    return 'Under Review';
}

/** application_id => delivered decision status, for the given applications. */
function acg_delivered_statuses(mysqli $conn, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($x) => $x > 0)));
    if (!$ids) {
        return [];
    }
    try {
        $t = $conn->query("SHOW TABLES LIKE 'application_status_emails'");
        if (!$t || $t->num_rows === 0) {
            return [];
        }
    } catch (Throwable) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    foreach (acg_fetch_all($conn, "SELECT application_id, status FROM application_status_emails WHERE application_id IN ({$in})", str_repeat('i', count($ids)), $ids) as $r) {
        $out[(int)$r['application_id']] = (string)$r['status'];
    }
    return $out;
}

/**
 * Rewrites application rows for display to their applicant: public status,
 * and internal assessment fields removed. Use on every applicant-facing
 * page or response (dashboard, my applications, view, exports to them).
 */
function acg_applicant_rows(mysqli $conn, array $rows): array
{
    $delivered = acg_delivered_statuses($conn, array_map(static fn($r) => (int)($r['application_id'] ?? 0), $rows));
    foreach ($rows as $i => $r) {
        $rows[$i] = acg_applicant_row($r, $delivered[(int)($r['application_id'] ?? 0)] ?? null);
    }
    return $rows;
}

function acg_applicant_row(array $row, ?string $delivered): array
{
    $row['status'] = acg_public_status((string)($row['status'] ?? ''), $delivered);
    foreach (['reviewer_notes', 'rejection_reason', 'score', 'avg_score', 'overall_score', 'review_count',
              'reviewer_name', 'reviewer_email', 'reviewed_by', 'reviewed_at', 'ai_score', 'ai_summary', 'ai_review'] as $f) {
        if (array_key_exists($f, $row)) {
            $row[$f] = null;
        }
    }
    return $row;
}

/* ============================================================
   WORKFLOW ACTIONS (permission checks are done by the caller;
   identity rules and the gate are enforced here)
============================================================ */

/**
 * Applications eligible for a new batch: this opportunity, in $outcome,
 * not yet delivered that outcome, and not in another live batch for it.
 */
function acg_eligible_applications(mysqli $conn, int $opportunityId, string $outcome): array
{
    return acg_fetch_all($conn, "
        SELECT a.application_id, a.startup_name, a.status,
               COALESCE(NULLIF(TRIM(a.email), ''), u.email, '') AS email,
               COALESCE(NULLIF(TRIM(a.contact_person), ''), u.full_name, a.startup_name) AS contact_name
        FROM applications a
        LEFT JOIN users u ON u.user_id = a.submitted_by
        LEFT JOIN application_status_emails e ON e.application_id = a.application_id
        WHERE a.opportunity_id = ? AND a.status = ?
          AND (e.application_id IS NULL OR e.status <> a.status)
          AND NOT EXISTS (
              SELECT 1 FROM app_comm_recipients r
              JOIN app_comm_batches b ON b.batch_id = r.batch_id
              WHERE r.application_id = a.application_id AND r.excluded = 0
                AND r.snapshot_status = a.status
                AND b.status <> 'cancelled'
                AND r.delivery_status NOT IN ('cancelled', 'blocked')
          )
        ORDER BY a.startup_name", 'is', [$opportunityId, $outcome]);
}

/** Recompute hash, bump revision, void approvals by moving back to draft. */
function acg_rehash(mysqli $conn, int $batchId, int $actorId, string $why): void
{
    $batch = acg_batch($conn, $batchId);
    $hash = acg_current_hash($conn, $batch);
    if ($hash === (string)$batch['content_hash']) {
        return;
    }
    acg_exec($conn, "UPDATE app_comm_batches SET content_hash = ?, revision = revision + 1, status = 'draft',
        released_by = NULL, released_at = NULL, released_hash = NULL, updated_at = ? WHERE batch_id = ?",
        'ssi', [$hash, acg_utc_sql(), $batchId]);
    acg_audit($conn, 'batch_revised', $actorId, (int)$batch['opportunity_id'], $batchId, null,
        ['why' => $why, 'revision' => (int)$batch['revision'] + 1, 'approvals_voided' => true]);
}

/** @return int|string new batch id or error */
function acg_create_batch(mysqli $conn, int $opportunityId, string $outcome, string $subject, string $body, int $actorId, array $onlyIds = []): int|string
{
    if (!acg_is_decision_status($outcome)) {
        return 'Choose an outcome.';
    }
    if (!acg_opportunity($conn, $opportunityId)) {
        return 'Opportunity not found.';
    }
    $subject = trim($subject);
    $body = trim($body);
    if ($subject === '' || $body === '') {
        return 'Subject and message are required.';
    }
    $eligible = acg_eligible_applications($conn, $opportunityId, $outcome);
    if ($onlyIds) {
        $want = array_flip(array_map('intval', $onlyIds));
        $eligible = array_values(array_filter($eligible, static fn($r) => isset($want[(int)$r['application_id']])));
    }
    if (!$eligible) {
        return "No {$outcome} applicants are waiting for this communication.";
    }

    $now = acg_utc_sql();
    $conn->begin_transaction();
    try {
        acg_exec($conn, "INSERT INTO app_comm_batches (opportunity_id, outcome_status, channel, subject, body, status, revision, content_hash, prepared_by, created_at, updated_at)
            VALUES (?, ?, 'email', ?, ?, 'draft', 1, '', ?, ?, ?)", 'isssiss', [$opportunityId, $outcome, $subject, $body, $actorId, $now, $now]);
        $batchId = (int)$conn->insert_id;
        foreach ($eligible as $r) {
            acg_exec($conn, 'INSERT INTO app_comm_recipients (batch_id, application_id, email, contact_name, snapshot_status) VALUES (?, ?, ?, ?, ?)',
                'iisss', [$batchId, (int)$r['application_id'], trim((string)$r['email']), (string)$r['contact_name'], (string)$r['status']]);
        }
        $batch = acg_batch($conn, $batchId);
        acg_exec($conn, 'UPDATE app_comm_batches SET content_hash = ? WHERE batch_id = ?', 'si', [acg_current_hash($conn, $batch), $batchId]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[application-comms] create: ' . $e->getMessage());
        return 'Could not create the communication.';
    }
    acg_audit($conn, 'batch_created', $actorId, $opportunityId, $batchId, null, ['outcome' => $outcome, 'recipients' => count($eligible)]);
    return $batchId;
}

function acg_editable(array $batch): bool
{
    return in_array((string)$batch['status'], ['draft', 'returned', 'awaiting_approval', 'approved'], true);
}

/** Edit content (and optionally exclude recipients). Voids approvals. */
function acg_update_batch(mysqli $conn, int $batchId, string $subject, string $body, array $excludeIds, int $actorId): bool|string
{
    $batch = acg_batch($conn, $batchId);
    if (!$batch) {
        return 'Communication not found.';
    }
    if (!acg_editable($batch)) {
        return 'Released, sent or cancelled communications cannot be edited. Cancel it and prepare a new one.';
    }
    $subject = trim($subject);
    $body = trim($body);
    if ($subject === '' || $body === '') {
        return 'Subject and message are required.';
    }
    $exclude = array_flip(array_map('intval', $excludeIds));
    try {
        acg_exec($conn, 'UPDATE app_comm_batches SET subject = ?, body = ?, updated_at = ? WHERE batch_id = ?', 'sssi', [$subject, $body, acg_utc_sql(), $batchId]);
        foreach (acg_recipients($conn, $batchId) as $r) {
            $x = isset($exclude[(int)$r['application_id']]) ? 1 : 0;
            if ($x !== (int)$r['excluded']) {
                acg_exec($conn, 'UPDATE app_comm_recipients SET excluded = ?, delivery_status = ? WHERE recipient_id = ?', 'isi', [$x, $x ? 'cancelled' : 'pending', (int)$r['recipient_id']]);
            }
        }
        acg_rehash($conn, $batchId, $actorId, 'edited');
    } catch (Throwable $e) {
        error_log('[application-comms] update: ' . $e->getMessage());
        return 'Could not save the changes.';
    }
    return true;
}

function acg_submit(mysqli $conn, int $batchId, int $actorId): bool|string
{
    $batch = acg_batch($conn, $batchId);
    if (!$batch || !in_array((string)$batch['status'], ['draft', 'returned'], true)) {
        return 'Only a draft or returned communication can be submitted for approval.';
    }
    $active = array_filter(acg_recipients($conn, $batchId), static fn($r) => !(int)$r['excluded']);
    if (!$active) {
        return 'There are no recipients left in this communication.';
    }
    acg_exec($conn, "UPDATE app_comm_batches SET status = 'awaiting_approval', return_reason = NULL, updated_at = ? WHERE batch_id = ?", 'si', [acg_utc_sql(), $batchId]);
    acg_audit($conn, 'batch_submitted', $actorId, (int)$batch['opportunity_id'], $batchId, null, ['revision' => (int)$batch['revision']]);
    return true;
}

/**
 * Record an approval or a return. $seenHash = the revision the approver
 * looked at (posted from the page), so an edit in between is never approved.
 */
function acg_decide(mysqli $conn, int $batchId, string $kind, string $decision, int $actorId, string $seenHash, string $reason = ''): bool|string
{
    if (!in_array($kind, ['selection', 'communication'], true) || !in_array($decision, ['approved', 'returned'], true)) {
        return 'Invalid approval.';
    }
    $batch = acg_batch($conn, $batchId);
    if (!$batch) {
        return 'Communication not found.';
    }
    if (!in_array((string)$batch['status'], ['awaiting_approval', 'approved'], true)) {
        return 'This communication is not awaiting approval.';
    }
    $hash = acg_current_hash($conn, $batch);
    if ($hash !== (string)$batch['content_hash'] || !hash_equals($hash, $seenHash)) {
        return 'The communication changed after you opened it. Reload and review it again.';
    }
    if ((int)$batch['prepared_by'] === $actorId) {
        return 'You prepared this communication, so you cannot approve or return it.';
    }
    foreach (acg_approvals($conn, $batchId) as $a) {
        if ((string)$a['content_hash'] === $hash && (int)$a['approver_id'] === $actorId) {
            return 'You have already recorded a decision on this revision. Each approval slot needs a different person.';
        }
    }
    if ($decision === 'returned' && trim($reason) === '') {
        return 'Give a reason for returning it.';
    }
    $policy = acg_policy($conn, (int)$batch['opportunity_id']);
    $needSel = max(1, (int)($policy['required_selection_approvals'] ?? ACG_DEFAULT_SELECTION_APPROVALS));
    if ($kind === 'communication' && $decision === 'approved') {
        $count = acg_count_approvals(acg_approvals($conn, $batchId), $hash, (int)$batch['prepared_by']);
        if (count($count['selection']) < $needSel) {
            return 'The selection decisions need their approvals before the communication can be approved.';
        }
    }
    try {
        acg_exec($conn, 'INSERT INTO app_comm_approvals (batch_id, content_hash, kind, approver_id, decision, reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'ississs', [$batchId, $hash, $kind, $actorId, $decision, mb_substr(trim($reason), 0, 2000), acg_utc_sql()]);
    } catch (Throwable $e) {
        return 'You have already recorded a decision on this revision.';
    }
    if ($decision === 'returned') {
        acg_exec($conn, "UPDATE app_comm_batches SET status = 'returned', return_reason = ?, updated_at = ? WHERE batch_id = ?", 'ssi', [mb_substr(trim($reason), 0, 2000), acg_utc_sql(), $batchId]);
    } else {
        $count = acg_count_approvals(acg_approvals($conn, $batchId), $hash, (int)$batch['prepared_by']);
        $needCom = max(1, (int)($policy['required_comms_approvals'] ?? ACG_DEFAULT_COMMS_APPROVALS));
        if (count($count['selection']) >= $needSel && count($count['comms']) >= $needCom) {
            acg_exec($conn, "UPDATE app_comm_batches SET status = 'approved', updated_at = ? WHERE batch_id = ? AND content_hash = ?", 'sis', [acg_utc_sql(), $batchId, $hash]);
        }
    }
    acg_audit($conn, $decision === 'approved' ? 'approval_recorded' : 'batch_returned', $actorId, (int)$batch['opportunity_id'], $batchId, null,
        ['kind' => $kind, 'revision' => (int)$batch['revision']] + ($reason !== '' ? ['reason' => mb_substr($reason, 0, 300)] : []));
    return true;
}

/** Explicit release, then immediate dispatch. @return array{ok:bool, errors:string[], sent:int, failed:int, blocked:int} */
function acg_release(mysqli $conn, int $batchId, int $actorId, bool $actorCanRelease): array
{
    $reasons = acg_gate($conn, $batchId, 'release', $actorCanRelease);
    $batch = acg_batch($conn, $batchId);
    if (!$reasons && $batch) {
        // Every recipient must be valid at release: no silent skipping.
        $live = acg_live_applications($conn, array_column(acg_recipients($conn, $batchId), 'application_id'));
        foreach (acg_recipients($conn, $batchId) as $r) {
            if ((int)$r['excluded']) {
                continue;
            }
            $p = acg_recipient_problem($r, $live[(int)$r['application_id']] ?? null, (int)$batch['opportunity_id']);
            if ($p !== null) {
                $reasons[] = ($r['contact_name'] ?: '#' . $r['application_id']) . ': ' . $p . ' Exclude it or prepare a new communication.';
            }
        }
    }
    if ($reasons) {
        acg_audit($conn, 'release_denied', $actorId, $batch ? (int)$batch['opportunity_id'] : null, $batchId, null, ['reasons' => array_slice($reasons, 0, 10)]);
        return ['ok' => false, 'errors' => $reasons, 'sent' => 0, 'failed' => 0, 'blocked' => 0];
    }
    $hash = (string)$batch['content_hash'];
    $n = acg_exec($conn, "UPDATE app_comm_batches SET status = 'released', released_by = ?, released_at = ?, released_hash = ?, updated_at = ?
        WHERE batch_id = ? AND status = 'approved' AND content_hash = ?", 'isssis', [$actorId, acg_utc_sql(), $hash, acg_utc_sql(), $batchId, $hash]);
    if ($n !== 1) {
        return ['ok' => false, 'errors' => ['This communication was already released or changed by someone else.'], 'sent' => 0, 'failed' => 0, 'blocked' => 0];
    }
    acg_audit($conn, 'batch_released', $actorId, (int)$batch['opportunity_id'], $batchId, null, ['revision' => (int)$batch['revision']]);
    return acg_dispatch($conn, $batchId, $actorId);
}

/**
 * Deliver pending recipients of a released batch. Safe to call repeatedly
 * and concurrently: each row is claimed with a conditional UPDATE and the
 * gate is re-run immediately before the provider hand-off.
 */
function acg_dispatch(mysqli $conn, int $batchId, int $actorId): array
{
    $out = ['ok' => true, 'errors' => [], 'sent' => 0, 'failed' => 0, 'blocked' => 0];
    $batch = acg_batch($conn, $batchId);
    if (!$batch) {
        return ['ok' => false, 'errors' => ['Communication not found.']] + $out;
    }
    $opp = acg_opportunity($conn, (int)$batch['opportunity_id']) ?? [];
    @set_time_limit(0);

    foreach (acg_recipients($conn, $batchId) as $r) {
        if ((int)$r['excluded'] || $r['delivery_status'] !== 'pending') {
            continue;
        }
        // Gate first: a deadline extension, revoked approval or edit stops the rest.
        $reasons = acg_gate($conn, $batchId, 'dispatch');
        if ($reasons) {
            $out['ok'] = false;
            $out['errors'] = $reasons;
            // The release no longer holds (deadline moved, screening reopened,
            // approvals changed...): revoke it so delivery needs a new,
            // explicit release once everything is valid again.
            acg_exec($conn, "UPDATE app_comm_batches SET status = 'approved', released_by = NULL, released_at = NULL, released_hash = NULL, updated_at = ?
                WHERE batch_id = ? AND status IN ('released', 'sending', 'partially_sent')", 'si', [acg_utc_sql(), $batchId]);
            acg_audit($conn, 'dispatch_blocked', $actorId, (int)$batch['opportunity_id'], $batchId, null, ['reasons' => array_slice($reasons, 0, 10), 'release_revoked' => true]);
            break;
        }
        $rid = (int)$r['recipient_id'];
        $claimed = acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'sending', attempts = attempts + 1, claimed_at = ?
            WHERE recipient_id = ? AND delivery_status = 'pending' AND excluded = 0", 'si', [acg_utc_sql(), $rid]);
        if ($claimed !== 1) {
            continue; // another worker has it
        }
        $live = acg_live_applications($conn, [(int)$r['application_id']])[(int)$r['application_id']] ?? null;
        $problem = acg_recipient_problem($r, $live, (int)$batch['opportunity_id']);
        $delivered = acg_delivered_statuses($conn, [(int)$r['application_id']])[(int)$r['application_id']] ?? null;
        if ($problem === null && $delivered === (string)$r['snapshot_status']) {
            $problem = 'Already told this outcome.';
        }
        if ($problem !== null) {
            acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'blocked', last_error = ? WHERE recipient_id = ?", 'si', [mb_substr($problem, 0, 500), $rid]);
            acg_audit($conn, 'recipient_blocked', $actorId, (int)$batch['opportunity_id'], $batchId, (int)$r['application_id'], ['reason' => $problem]);
            $out['blocked']++;
            continue;
        }

        $result = acg_send_one($batch, $r, $opp);
        if ($result === true) {
            acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'sent', sent_at = ?, last_error = NULL WHERE recipient_id = ?", 'si', [acg_utc_sql(), $rid]);
            appstatus_mark_sent($conn, (int)$r['application_id'], (string)$r['snapshot_status'], $actorId);
            if (function_exists('nsp_on_application_status_change')) {
                nsp_on_application_status_change($conn, (int)$r['application_id'], (string)$r['snapshot_status'], true);
            }
            acg_audit($conn, 'recipient_sent', $actorId, (int)$batch['opportunity_id'], $batchId, (int)$r['application_id']);
            $out['sent']++;
        } else {
            acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'failed', last_error = ? WHERE recipient_id = ?", 'si', [mb_substr((string)$result, 0, 500), $rid]);
            acg_audit($conn, 'recipient_failed', $actorId, (int)$batch['opportunity_id'], $batchId, (int)$r['application_id'], ['error' => mb_substr((string)$result, 0, 200)]);
            $out['failed']++;
        }
    }
    acg_refresh_batch_status($conn, $batchId);
    return $out;
}

function acg_refresh_batch_status(mysqli $conn, int $batchId): void
{
    $batch = acg_batch($conn, $batchId);
    if (!$batch || !in_array((string)$batch['status'], ['released', 'sending', 'sent', 'partially_sent'], true)) {
        return;
    }
    $c = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'blocked' => 0];
    foreach (acg_recipients($conn, $batchId) as $r) {
        if (!(int)$r['excluded'] && isset($c[$r['delivery_status']])) {
            $c[$r['delivery_status']]++;
        }
    }
    $status = ($c['pending'] + $c['sending']) > 0 ? 'released' : (($c['failed'] + $c['blocked']) > 0 ? 'partially_sent' : 'sent');
    acg_exec($conn, 'UPDATE app_comm_batches SET status = ?, updated_at = ? WHERE batch_id = ?', 'ssi', [$status, acg_utc_sql(), $batchId]);
}

/** Failed rows back to pending, then dispatch (still fully gated). */
function acg_retry_failed(mysqli $conn, int $batchId, int $actorId): array
{
    $batch = acg_batch($conn, $batchId);
    if (!$batch || !in_array((string)$batch['status'], ['released', 'partially_sent'], true)) {
        return ['ok' => false, 'errors' => ['Only a released communication can be retried.'], 'sent' => 0, 'failed' => 0, 'blocked' => 0];
    }
    $reasons = acg_gate($conn, $batchId, 'dispatch');
    if ($reasons) {
        return ['ok' => false, 'errors' => $reasons, 'sent' => 0, 'failed' => 0, 'blocked' => 0];
    }
    acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'pending' WHERE batch_id = ? AND delivery_status = 'failed' AND excluded = 0", 'i', [$batchId]);
    acg_exec($conn, "UPDATE app_comm_batches SET status = 'released' WHERE batch_id = ?", 'i', [$batchId]);
    acg_audit($conn, 'retry_failed', $actorId, (int)$batch['opportunity_id'], $batchId);
    return acg_dispatch($conn, $batchId, $actorId);
}

/**
 * A row stuck in 'sending' may or may not have reached the provider.
 * Staff decide after checking the mail log: 'sent' records it as delivered,
 * 'failed' allows a deliberate retry. Never resent automatically.
 */
function acg_reconcile(mysqli $conn, int $recipientId, string $as, int $actorId): bool|string
{
    if (!in_array($as, ['sent', 'failed'], true)) {
        return 'Invalid choice.';
    }
    $r = acg_fetch_one($conn, 'SELECT * FROM app_comm_recipients WHERE recipient_id = ?', 'i', [$recipientId]);
    if (!$r || $r['delivery_status'] !== 'sending') {
        return 'Only a message stuck in "sending" can be reconciled.';
    }
    $claimedAt = $r['claimed_at'] ? new DateTimeImmutable((string)$r['claimed_at'], new DateTimeZone('UTC')) : null;
    if ($claimedAt && acg_now_utc()->getTimestamp() - $claimedAt->getTimestamp() < ACG_STALE_SENDING_SECONDS) {
        return 'This message may still be sending. Try again in a few minutes.';
    }
    $batch = acg_batch($conn, (int)$r['batch_id']);
    if ($as === 'sent') {
        acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'sent', sent_at = ?, last_error = 'Reconciled as sent' WHERE recipient_id = ? AND delivery_status = 'sending'", 'si', [acg_utc_sql(), $recipientId]);
        appstatus_mark_sent($conn, (int)$r['application_id'], (string)$r['snapshot_status'], $actorId);
    } else {
        acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'failed', last_error = 'Reconciled as not sent' WHERE recipient_id = ? AND delivery_status = 'sending'", 'i', [$recipientId]);
    }
    acg_audit($conn, 'recipient_reconciled', $actorId, $batch ? (int)$batch['opportunity_id'] : null, (int)$r['batch_id'], (int)$r['application_id'], ['as' => $as]);
    acg_refresh_batch_status($conn, (int)$r['batch_id']);
    return true;
}

function acg_cancel(mysqli $conn, int $batchId, int $actorId): bool|string
{
    $batch = acg_batch($conn, $batchId);
    if (!$batch || in_array((string)$batch['status'], ['sent', 'cancelled'], true)) {
        return 'This communication cannot be cancelled.';
    }
    $conn->begin_transaction();
    try {
        acg_exec($conn, "UPDATE app_comm_batches SET status = 'cancelled', cancelled_by = ?, cancelled_at = ?, released_hash = NULL, updated_at = ? WHERE batch_id = ?", 'issi', [$actorId, acg_utc_sql(), acg_utc_sql(), $batchId]);
        acg_exec($conn, "UPDATE app_comm_recipients SET delivery_status = 'cancelled' WHERE batch_id = ? AND delivery_status IN ('pending', 'failed')", 'i', [$batchId]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return 'Could not cancel.';
    }
    acg_audit($conn, 'batch_cancelled', $actorId, (int)$batch['opportunity_id'], $batchId);
    return true;
}

/* ---------------- policy & screening ---------------- */

function acg_save_policy(mysqli $conn, int $opportunityId, array $in, int $actorId): bool|string
{
    $opp = acg_opportunity($conn, $opportunityId);
    if (!$opp) {
        return 'Opportunity not found.';
    }
    $old = acg_policy($conn, $opportunityId);
    $sel = (int)($in['required_selection_approvals'] ?? ACG_DEFAULT_SELECTION_APPROVALS);
    $com = (int)($in['required_comms_approvals'] ?? ACG_DEFAULT_COMMS_APPROVALS);
    if ($sel < 1 || $sel > 5 || $com < 1 || $com > 5) {
        return 'Approval counts must be between 1 and 5.';
    }
    $tzName = trim((string)($in['timezone'] ?? ACG_DEFAULT_TIMEZONE));
    try {
        new DateTimeZone($tzName);
    } catch (Throwable) {
        return 'Unknown timezone.';
    }
    $closingUtc = null;
    $local = trim((string)($in['closing_local'] ?? ''));
    if ($local !== '') {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $local, new DateTimeZone($tzName));
        if (!$dt) {
            return 'Enter the release cutoff as a date and time.';
        }
        $closingUtc = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    $enabled = !empty($in['comms_enabled']) ? 1 : 0;
    $now = acg_utc_sql();
    acg_exec($conn, 'INSERT INTO app_comm_policies (opportunity_id, comms_enabled, required_selection_approvals, required_comms_approvals, timezone, closing_at, updated_by, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE comms_enabled = VALUES(comms_enabled), required_selection_approvals = VALUES(required_selection_approvals),
            required_comms_approvals = VALUES(required_comms_approvals), timezone = VALUES(timezone), closing_at = VALUES(closing_at),
            updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
        'iiiissis', [$opportunityId, $enabled, $sel, $com, $tzName, $closingUtc, $actorId, $now]);
    $details = ['comms_enabled' => $enabled, 'selection' => $sel, 'comms' => $com, 'timezone' => $tzName, 'closing_at_utc' => $closingUtc];
    if ($old) {
        $details['previous'] = [
            'comms_enabled' => (int)$old['comms_enabled'], 'selection' => (int)$old['required_selection_approvals'],
            'comms' => (int)$old['required_comms_approvals'], 'timezone' => $old['timezone'], 'closing_at_utc' => $old['closing_at'],
        ];
        if ($sel < (int)$old['required_selection_approvals'] || $com < (int)$old['required_comms_approvals']) {
            $details['approvals_lowered'] = true;
        }
    }
    acg_audit($conn, 'policy_saved', $actorId, $opportunityId, null, null, $details);
    return true;
}

function acg_finalize_screening(mysqli $conn, int $opportunityId, int $actorId): bool|string
{
    $opp = acg_opportunity($conn, $opportunityId);
    $policy = acg_policy($conn, $opportunityId);
    if (!$opp || !$policy) {
        return 'Set up the communication policy first.';
    }
    $close = acg_effective_close($policy, $opp);
    if ($close === null) {
        return 'Set a deadline or release cutoff first.';
    }
    if (acg_now_utc() < $close) {
        return 'Screening cannot be confirmed finished while the application window is open.';
    }
    $fp = acg_window_fingerprint($policy, $opp);
    acg_exec($conn, 'UPDATE app_comm_policies SET screening_finalized_at = ?, screening_finalized_by = ?, finalized_fingerprint = ? WHERE opportunity_id = ?',
        'sisi', [acg_utc_sql(), $actorId, $fp, $opportunityId]);
    acg_audit($conn, 'screening_finalized', $actorId, $opportunityId);
    return true;
}

function acg_reopen_screening(mysqli $conn, int $opportunityId, int $actorId): bool|string
{
    acg_exec($conn, 'UPDATE app_comm_policies SET screening_finalized_at = NULL, screening_finalized_by = NULL, finalized_fingerprint = NULL WHERE opportunity_id = ?', 'i', [$opportunityId]);
    acg_audit($conn, 'screening_reopened', $actorId, $opportunityId);
    return true;
}

/* ============================================================
   DELIVERY
============================================================ */

function acg_render(array $batch, array $recipient, array $opp): array
{
    $vars = [
        'name' => trim((string)($recipient['contact_name'] ?? '')) ?: 'Applicant',
        'opportunity' => trim((string)($opp['opportunity_title'] ?? '')) ?: 'the opportunity',
        'reference' => 'APP-' . str_pad((string)(int)$recipient['application_id'], 6, '0', STR_PAD_LEFT),
    ];
    $subject = acg_fill((string)$batch['subject'], $vars, false);
    $content = acg_fill((string)$batch['body'], $vars, true)
        . '<p style="font-size:12px;color:#666;">Reference: ' . htmlspecialchars($vars['reference'], ENT_QUOTES, 'UTF-8') . '</p>';
    $html = function_exists('email_wrapper') ? email_wrapper($content, 'Application update') : $content;
    $alt = acg_fill((string)$batch['body'], $vars, false) . "\n\nReference: " . $vars['reference'];
    return [$subject, $html, $alt];
}

/** Provider hand-off. Tests set $GLOBALS['acg_transport'] to a fake. */
function acg_send_one(array $batch, array $recipient, array $opp): bool|string
{
    $transport = $GLOBALS['acg_transport'] ?? null;
    if (!is_callable($transport)) {
        require_once __DIR__ . '/mail-function.php';
        if (!function_exists('sendEmail')) {
            return 'Mail unavailable.';
        }
        $transport = static fn(string $to, string $subject, string $html, string $alt) => sendEmail($to, $subject, $html, $alt);
    }
    [$subject, $html, $alt] = acg_render($batch, $recipient, $opp);
    try {
        $result = $transport(trim((string)$recipient['email']), $subject, $html, $alt);
    } catch (Throwable $e) {
        error_log('[application-comms] send: ' . $e->getMessage());
        return 'Email could not be sent.';
    }
    return $result === true ? true : (is_string($result) && $result !== '' ? $result : 'Email could not be sent.');
}
