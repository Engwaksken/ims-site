<?php
declare(strict_types=1);

require_once __DIR__ . '/web-push.php';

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
/**
 * Outcome value of a general (non-decision) message, e.g. a request for
 * information. It reveals no outcome, so it needs no deadline or screening
 * confirmation, but still needs independent communications approval and an
 * explicit release, and never changes what the applicant sees.
 */
const ACG_GENERAL = 'General';

/** what => [permission name, default roles, label]. One place for page, inbox and notifications. */
const ACG_PERMS = [
    'view'      => ['applications.comms_view', ['Administrator', 'Programs Lead', 'MEAL Lead', 'Program Director', 'Executive Director', 'Chief of Operations'], 'See application decision communications and their status'],
    'policy'    => ['applications.comms_policy', ['Administrator'], 'Configure an opportunity\'s decision communication policy (cutoff, timezone, approval counts)'],
    'assign'    => ['applications.comms_assign', ['Administrator', 'Programs Lead', 'Program Director', 'Chief of Operations'], 'Assign the named approvers and release officers for an opportunity\'s communications'],
    'finalize'  => ['applications.screening_finalize', ['Administrator', 'Program Director', 'Programs Lead'], 'Confirm that screening of an opportunity is finished (or reopen it)'],
    'prepare'   => ['applications.comms_prepare', ['Administrator', 'Programs Lead'], 'Prepare applicant decision communications (content and recipients)'],
    'selection' => ['applications.selection_approve', ['Administrator', 'Program Director', 'Programs Lead', 'Executive Director'], 'Approve or return selection decisions before they are communicated'],
    'comms'     => ['applications.comms_approve', ['Administrator', 'Executive Director', 'Program Director'], 'Independently approve the content and audience of decision communications'],
    'release'   => ['applications.comms_release', ['Administrator', 'Executive Director'], 'Release approved decision communications to applicants'],
    'export'    => ['applications.comms_audit_export', ['Administrator', 'Executive Director'], 'Export the decision communication audit trail'],
];

/** Approval slot kinds that can be limited to named people per opportunity. */
const ACG_MEMBER_KINDS = ['selection' => 'Selection approvers', 'communication' => 'Communications approvers', 'release' => 'Release officers'];

/** Can the signed-in user do $what (key of ACG_PERMS)? */
function acg_can(string $what): bool
{
    if (!isset(ACG_PERMS[$what]) || !function_exists('ims_allowed')) {
        return false;
    }
    [$perm, $roles, $label] = ACG_PERMS[$what];
    return ims_allowed($perm, $roles, $label);
}

/**
 * Per-opportunity named people for a slot. No names for that kind = anyone
 * holding the permission; names = only them (they still need the permission).
 */
/** Roles that can never be assigned (people outside the organisation). */
const ACG_NOT_ASSIGNABLE = ['Applicant', 'Member', 'Visitor', 'Event Attendee', 'Guest', 'Donor/Partner', 'Beneficiary'];

/**
 * May $userId act in $slot (selection | communication | release) for an
 * opportunity? People named for the slot may act even without the role
 * permission (being assigned is the authorisation); when nobody is named,
 * the role permission decides.
 */
function acg_slot_ok(array $members, string $slot, int $userId, bool $hasPermission): bool
{
    $named = array_map(static fn($m) => (int)$m['user_id'], array_filter($members, static fn($m) => ($m['kind'] ?? '') === $slot));
    return $named ? in_array($userId, $named, true) : $hasPermission;
}

/** Opportunity ids where $userId is named in any slot. @return list<int> */
function acg_named_opportunities(mysqli $conn, int $userId): array
{
    return array_map('intval', array_column(acg_fetch_all($conn, 'SELECT DISTINCT opportunity_id FROM app_comm_scope_members WHERE user_id = ?', 'i', [$userId]), 'opportunity_id'));
}

/** Active staff (incl. reviewers and consultants) who can be assigned. */
function acg_assignable_users(mysqli $conn): array
{
    $in = implode(',', array_fill(0, count(ACG_NOT_ASSIGNABLE), '?'));
    return acg_fetch_all($conn, "SELECT user_id, full_name, role FROM users WHERE is_active = 1 AND role NOT IN ({$in}) ORDER BY full_name",
        str_repeat('s', count(ACG_NOT_ASSIGNABLE)), ACG_NOT_ASSIGNABLE);
}

function acg_scope_allows(array $members, string $kind, int $userId): bool
{
    $named = array_map(static fn($m) => (int)$m['user_id'], array_filter($members, static fn($m) => ($m['kind'] ?? '') === $kind));
    return !$named || in_array($userId, $named, true);
}

function acg_is_general(?array $batch): bool
{
    return $batch !== null && (string)($batch['outcome_status'] ?? '') === ACG_GENERAL;
}

/* ============================================================
   PURE HELPERS (no database; unit-tested)
============================================================ */

function acg_is_decision_status(string $status): bool
{
    // Case-insensitive: production data holds e.g. 'shortlisted' as well as 'Shortlisted'.
    return in_array(strtolower(trim($status)), array_map('strtolower', ACG_DECISION_STATUSES), true);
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
function acg_recipient_problem(array $recipient, ?array $current, int $opportunityId, bool $checkStatus = true): ?string
{
    if ($current === null) {
        return 'Application no longer exists.';
    }
    if ((int)$current['opportunity_id'] !== $opportunityId) {
        return 'Application belongs to another opportunity.';
    }
    if ($checkStatus && (string)$current['status'] !== (string)$recipient['snapshot_status']) {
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
 * (bool, release mode), actor_id (int, release mode), members (scope
 * member rows), mode ('release'|'dispatch'|'status').
 * A general message (ACG_GENERAL) reveals no outcome: the scope checks
 * (policy, window, screening) do not apply to it; everything else does.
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
    if (acg_is_general($batch)) {
        $reasons = [];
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
    $needSel = acg_need_selection($policy, $batch);
    $needCom = max(1, (int)($policy['required_comms_approvals'] ?? ACG_DEFAULT_COMMS_APPROVALS));
    if ($count['returned']) {
        $reasons[] = 'An approver returned this revision for correction.';
    }
    if ($needSel > 0 && count($count['selection']) < $needSel) {
        $reasons[] = 'Selection approvals: ' . count($count['selection']) . " of {$needSel} distinct approvers.";
    }
    if (count($count['comms']) < $needCom) {
        $reasons[] = 'Communications approvals: ' . count($count['comms']) . " of {$needCom} independent approvers.";
    }

    if ($mode === 'release') {
        $actor = (int)($in['actor_id'] ?? 0);
        if (empty($in['actor_can_release'])) {
            $reasons[] = 'You are not authorised to release decision communications.';
        } elseif (!acg_scope_allows((array)($in['members'] ?? []), 'release', $actor)) {
            $reasons[] = 'You are not one of the release officers named for this opportunity.';
        }
        // Independent release: policy default on, and always on without a policy.
        if ((int)($policy['release_independent'] ?? 1) === 1 && $actor > 0
            && ($actor === (int)$batch['prepared_by'] || in_array($actor, $count['selection'], true) || in_array($actor, $count['comms'], true))) {
            $reasons[] = 'The release must be made by someone who did not prepare or approve this communication.';
        }
    }
    if ($mode === 'dispatch') {
        if ((int)($batch['released_by'] ?? 0) <= 0 || (string)($batch['released_hash'] ?? '') !== $hash) {
            $reasons[] = 'There is no valid release authorisation for this revision.';
        }
    }

    return $reasons;
}

/** Selection approvals a batch needs: none for a general message. */
function acg_need_selection(?array $policy, ?array $batch): int
{
    return acg_is_general($batch) ? 0 : max(1, (int)($policy['required_selection_approvals'] ?? ACG_DEFAULT_SELECTION_APPROVALS));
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
        ACG_GENERAL => [
            'Your application for {opportunity}',
            "Dear {name},\n\nThank you for your application for {opportunity}.\n\n[Your message. Do not mention any selection outcome here.]",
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
            release_independent TINYINT(1) NOT NULL DEFAULT 1,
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
        "CREATE TABLE IF NOT EXISTS app_comm_scope_members (
            opportunity_id INT NOT NULL,
            kind VARCHAR(20) NOT NULL,
            user_id INT NOT NULL,
            added_by INT NULL,
            added_at DATETIME NOT NULL,
            PRIMARY KEY (opportunity_id, kind, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    try {
        foreach ($sql as $q) {
            if (!$conn->query($q)) {
                error_log('[application-comms] schema: ' . $conn->error);
                return $ok = false;
            }
        }
        // Policies created before release_independent existed.
        $col = $conn->query("SHOW COLUMNS FROM app_comm_policies LIKE 'release_independent'");
        if ($col && $col->num_rows === 0) {
            $conn->query('ALTER TABLE app_comm_policies ADD COLUMN release_independent TINYINT(1) NOT NULL DEFAULT 1 AFTER timezone');
        }
        // The delivered-outcome ledger (also used by acg_public_status).
        require_once __DIR__ . '/application-status-emails.php';
        $ok = appstatus_ensure_schema($conn);
        if ($ok) {
            acg_permission_defaults($conn);
            acg_align_collation($conn, ['app_comm_policies', 'app_comm_batches', 'app_comm_recipients', 'app_comm_approvals',
                'app_comm_audit', 'app_comm_scope_members', 'application_status_emails']);
        }
    } catch (Throwable $e) {
        error_log('[application-comms] schema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/**
 * Role defaults added after a permission was first registered are granted
 * once (recorded in the audit trail), so later changes on the Role
 * Permissions page are never overridden.
 */
function acg_permission_defaults(mysqli $conn): void
{
    $marker = 'permission_defaults_v2';
    try {
        if (!function_exists('ims_perm_grant_many') || !function_exists('ims_perm_registry')
            || acg_fetch_one($conn, 'SELECT 1 AS x FROM app_comm_audit WHERE event = ? LIMIT 1', 's', [$marker])) {
            return;
        }
        $granted = [];
        foreach (['view', 'assign'] as $what) {
            $key = ims_action_key(ACG_PERMS[$what][0]);
            if (isset(ims_perm_registry($conn)[$key])) {
                ims_perm_grant_many($conn, $key, ['Chief of Operations']);
                $granted[$key] = ['Chief of Operations'];
            }
        }
        acg_audit($conn, $marker, null, null, null, null, ['granted' => $granted]);
    } catch (Throwable $e) {
        error_log('[application-comms] permission defaults: ' . $e->getMessage());
    }
}

/**
 * Give our tables the same text collation as `applications`. Tables created
 * with the server default (e.g. utf8mb4_general_ci) next to utf8mb4_unicode_ci
 * application tables make every join/compare on text fail with "Illegal mix
 * of collations". Converts only tables whose collation differs; small tables.
 */
function acg_align_collation(mysqli $conn, array $tables): void
{
    try {
        $row = acg_fetch_one($conn, "SELECT table_collation AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'applications'", '', []);
        $target = (string)($row['c'] ?? '');
        if (!preg_match('/^(utf8mb4|utf8mb3|utf8)_[a-z0-9_]+$/', $target)) {
            return;
        }
        $charset = explode('_', $target)[0];
        $in = implode(',', array_fill(0, count($tables), '?'));
        $rows = acg_fetch_all($conn, "SELECT table_name AS t, table_collation AS c FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN ({$in})", str_repeat('s', count($tables)), array_values($tables));
        foreach ($rows as $r) {
            if ((string)$r['c'] !== $target && in_array((string)$r['t'], $tables, true)) {
                if (!$conn->query('ALTER TABLE `' . $r['t'] . "` CONVERT TO CHARACTER SET {$charset} COLLATE {$target}")) {
                    error_log('[application-comms] collation ' . $r['t'] . ': ' . $conn->error);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[application-comms] collation: ' . $e->getMessage());
    }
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
        throw new RuntimeException(ims_db_error($conn->error));
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $err = ims_db_error($stmt->error);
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

function acg_members(mysqli $conn, int $opportunityId): array
{
    return acg_fetch_all($conn, 'SELECT kind, user_id FROM app_comm_scope_members WHERE opportunity_id = ?', 'i', [$opportunityId]);
}

/**
 * Active users who hold permission $what (key of ACG_PERMS): from the Role
 * Permissions grants, or the default roles while the permission is not yet
 * registered. Limited to the opportunity's named people for $kind.
 *
 * @return int[]
 */
function acg_users_with(mysqli $conn, string $what, int $opportunityId = 0, ?string $kind = null): array
{
    if (!isset(ACG_PERMS[$what])) {
        return [];
    }
    if ($kind !== null && $opportunityId > 0) {
        $named = array_map(static fn($m) => (int)$m['user_id'], array_filter(acg_members($conn, $opportunityId), static fn($m) => $m['kind'] === $kind));
        if ($named) {
            $in = implode(',', array_fill(0, count($named), '?'));
            return array_map('intval', array_column(acg_fetch_all($conn, "SELECT user_id FROM users WHERE is_active = 1 AND user_id IN ({$in})",
                str_repeat('i', count($named)), $named), 'user_id'));
        }
    }
    [$perm, $roles] = ACG_PERMS[$what];
    $key = function_exists('ims_action_key') ? ims_action_key($perm) : 'action:' . $perm;
    try {
        $reg = $conn->query("SHOW TABLES LIKE 'ims_permissions'");
        if ($reg && $reg->num_rows > 0 && acg_fetch_one($conn, 'SELECT 1 AS x FROM ims_permissions WHERE perm_key = ?', 's', [$key])) {
            $roles = array_column(acg_fetch_all($conn, 'SELECT role_name FROM ims_role_permissions WHERE perm_key = ?', 's', [$key]), 'role_name');
        }
    } catch (Throwable) {
        // keep the default roles
    }
    if (!$roles) {
        return [];
    }
    $in = implode(',', array_fill(0, count($roles), '?'));
    $ids = array_map('intval', array_column(acg_fetch_all($conn, "SELECT user_id FROM users WHERE is_active = 1 AND role IN ({$in})", str_repeat('s', count($roles)), array_values($roles)), 'user_id'));
    if ($kind !== null && $opportunityId > 0) {
        $members = acg_members($conn, $opportunityId);
        $ids = array_values(array_filter($ids, static fn($id) => acg_scope_allows($members, $kind, $id)));
    }
    return $ids;
}

/** Bell notification (notify_user) to each user, skipping $exclude. Never throws. */
function acg_notify(array $userIds, string $title, string $message, int $batchId, array $exclude = [], string $url = '', string $refType = 'app_comm_batch'): void
{
    $exclude = array_map('intval', $exclude);
    $url = $url !== '' ? $url : 'application-communications?batch_id=' . $batchId . '#batch';
    $conn = $GLOBALS['acg_push_conn'] ?? (function_exists('db_connect') ? db_connect() : ($GLOBALS['conn'] ?? null));
    foreach (array_unique(array_map('intval', $userIds)) as $uid) {
        if ($uid > 0 && !in_array($uid, $exclude, true)) {
            try {
                if (function_exists('notify_user')) {
                    notify_user($uid, $title, $message, 'info', $batchId, $refType, false); // push below, with its own link
                }
                // Browser push to the person's subscribed devices (if any), unless they turned pop-ups off.
                if ($conn instanceof mysqli && (!function_exists('np_popup_allowed') || np_popup_allowed($conn, $uid, $refType))) {
                    wp_push_user($conn, $uid, $title, $message, $url);
                }
            } catch (Throwable $e) {
                error_log('[application-comms] notify: ' . $e->getMessage());
            }
        }
    }
}

/** "Rejected communication for <opportunity>" for messages. */
function acg_batch_label(mysqli $conn, array $batch): string
{
    $opp = acg_opportunity($conn, (int)$batch['opportunity_id']);
    $what = acg_is_general($batch) ? 'General message' : (string)$batch['outcome_status'] . ' communication';
    return $what . ' for ' . (string)($opp['opportunity_title'] ?? 'an opportunity');
}

/**
 * Communications waiting for $uid to act, each with 'needs'. $can = the
 * user's permissions (keys of ACG_PERMS => bool). Used by the page inbox and
 * the dashboard "Waiting for your response" list.
 */
function acg_waiting_for(mysqli $conn, int $uid, array $can): array
{
    $out = [];
    $rows = acg_fetch_all($conn, "SELECT b.*, o.opportunity_title FROM app_comm_batches b
        JOIN application_opportunities o ON o.opportunity_id = b.opportunity_id
        WHERE b.status IN ('awaiting_approval', 'approved', 'returned', 'released', 'partially_sent')
        ORDER BY b.updated_at");
    foreach ($rows as $b) {
        $oppId = (int)$b['opportunity_id'];
        $members = acg_members($conn, $oppId);
        $hash = (string)$b['content_hash'];
        $approvals = acg_approvals($conn, (int)$b['batch_id']);
        $decided = false;
        foreach ($approvals as $a) {
            if ($a['content_hash'] === $hash && (int)$a['approver_id'] === $uid) {
                $decided = true;
            }
        }
        $mine = (int)$b['prepared_by'] === $uid;
        $policy = acg_policy($conn, $oppId);
        $count = acg_count_approvals($approvals, $hash, (int)$b['prepared_by']);
        $needs = null;
        if ($b['status'] === 'awaiting_approval' && !$decided && !$mine) {
            $selDone = count($count['selection']) >= acg_need_selection($policy, $b);
            if (!$selDone && acg_slot_ok($members, 'selection', $uid, !empty($can['selection']))) {
                $needs = 'Approve selection decisions';
            } elseif ($selDone && acg_slot_ok($members, 'communication', $uid, !empty($can['comms']))) {
                $needs = 'Approve content and audience';
            }
        } elseif ($b['status'] === 'approved' && acg_slot_ok($members, 'release', $uid, !empty($can['release']))) {
            $independent = (int)($policy['release_independent'] ?? 1) === 1;
            if (!$independent || (!$mine && !in_array($uid, $count['selection'], true) && !in_array($uid, $count['comms'], true))) {
                $needs = 'Ready to release';
            }
        } elseif ($b['status'] === 'returned' && $mine) {
            $needs = 'Returned to you for correction';
        } elseif (in_array($b['status'], ['released', 'partially_sent'], true) && acg_slot_ok($members, 'release', $uid, !empty($can['release']))) {
            $needs = 'Delivery needs attention';
        }
        if ($needs !== null) {
            $out[] = $b + ['needs' => $needs];
        }
    }
    return $out;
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
function acg_gate(mysqli $conn, int $batchId, string $mode, bool $actorCanRelease = false, int $actorId = 0): array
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
        'actor_id' => $actorId,
        'members' => acg_members($conn, $oppId),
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
    // Rows seeded without evidence of delivery (verified = 0) stay hidden from
    // applicants until staff confirm them. A ledger without the column
    // predates that rule: its rows all record real outcome emails.
    static $hasVerified = null;
    if ($hasVerified === null) {
        try {
            $c = $conn->query("SHOW COLUMNS FROM application_status_emails LIKE 'verified'");
            $hasVerified = $c && $c->num_rows > 0;
        } catch (Throwable) {
            $hasVerified = false;
        }
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    $sql = "SELECT application_id, status FROM application_status_emails WHERE application_id IN ({$in})" . ($hasVerified ? ' AND verified = 1' : '');
    foreach (acg_fetch_all($conn, $sql, str_repeat('i', count($ids)), $ids) as $r) {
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

/**
 * Outcomes recorded as sent without evidence (the ledger was created after
 * outcomes already existed). Hidden from applicants and never sent
 * automatically until an authorised person says whether the applicant was told.
 */
function acg_unverified(mysqli $conn, int $opportunityId): array
{
    try {
        $c = $conn->query("SHOW COLUMNS FROM application_status_emails LIKE 'verified'");
        if (!$c || $c->num_rows === 0) {
            return [];
        }
    } catch (Throwable) {
        return [];
    }
    return acg_fetch_all($conn, "SELECT e.application_id, e.status, a.startup_name, a.status AS current_status
        FROM application_status_emails e JOIN applications a ON a.application_id = e.application_id
        WHERE e.verified = 0 AND a.opportunity_id = ? ORDER BY a.startup_name", 'i', [$opportunityId]);
}

/** $as 'told' = confirm delivered (the applicant then sees it); 'not_told' = remove, so it can be communicated. */
function acg_resolve_unverified(mysqli $conn, int $opportunityId, array $ids, string $as, int $actorId): bool|string
{
    if (!in_array($as, ['told', 'not_told'], true)) {
        return 'Invalid choice.';
    }
    $want = array_map('intval', $ids);
    $rows = array_filter(acg_unverified($conn, $opportunityId), static fn($r) => in_array((int)$r['application_id'], $want, true));
    if (!$rows) {
        return 'Select at least one application.';
    }
    foreach ($rows as $r) {
        $aid = (int)$r['application_id'];
        if ($as === 'told') {
            acg_exec($conn, 'UPDATE application_status_emails SET verified = 1, sent_by = COALESCE(sent_by, ?) WHERE application_id = ? AND verified = 0', 'ii', [$actorId, $aid]);
        } else {
            acg_exec($conn, 'DELETE FROM application_status_emails WHERE application_id = ? AND verified = 0', 'i', [$aid]);
        }
        acg_audit($conn, $as === 'told' ? 'legacy_outcome_confirmed' : 'legacy_outcome_not_told', $actorId, $opportunityId, null, $aid, ['status' => $r['status']]);
    }
    return true;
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
    $general = $outcome === ACG_GENERAL;
    if (!$general && !acg_is_decision_status($outcome)) {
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
    if ($general && !$onlyIds) {
        return 'Choose the applicants who should receive this message.';
    }
    $eligible = $general ? acg_general_candidates($conn, $opportunityId) : acg_eligible_applications($conn, $opportunityId, $outcome);
    if ($onlyIds) {
        $want = array_flip(array_map('intval', $onlyIds));
        $eligible = array_values(array_filter($eligible, static fn($r) => isset($want[(int)$r['application_id']])));
    }
    if (!$eligible) {
        return $general ? 'None of the chosen applicants can receive a message.' : "No {$outcome} applicants are waiting for this communication.";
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

/** Applicants of the opportunity who can receive a general message (submitted, any status). */
function acg_general_candidates(mysqli $conn, int $opportunityId): array
{
    return acg_fetch_all($conn, "
        SELECT a.application_id, a.startup_name, a.status,
               COALESCE(NULLIF(TRIM(a.email), ''), u.email, '') AS email,
               COALESCE(NULLIF(TRIM(a.contact_person), ''), u.full_name, a.startup_name) AS contact_name
        FROM applications a
        LEFT JOIN users u ON u.user_id = a.submitted_by
        WHERE a.opportunity_id = ? AND a.status NOT IN ('Draft', '')
        ORDER BY a.startup_name", 'i', [$opportunityId]);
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
    $oppId = (int)$batch['opportunity_id'];
    $who = acg_is_general($batch) ? acg_users_with($conn, 'comms', $oppId, 'communication') : acg_users_with($conn, 'selection', $oppId, 'selection');
    acg_notify($who, 'Approval needed', acg_batch_label($conn, $batch) . ' is waiting for your approval.', $batchId, [$actorId]);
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
    if ($kind === 'selection' && acg_is_general($batch)) {
        return 'A general message has no selection decisions to approve.';
    }
    if (!acg_scope_allows(acg_members($conn, (int)$batch['opportunity_id']), $kind, $actorId)) {
        return 'You are not one of the ' . strtolower(ACG_MEMBER_KINDS[$kind]) . ' named for this opportunity.';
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
    $needSel = acg_need_selection($policy, $batch);
    $selBefore = count(acg_count_approvals(acg_approvals($conn, $batchId), $hash, (int)$batch['prepared_by'])['selection']);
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
    $oppId = (int)$batch['opportunity_id'];
    $label = acg_batch_label($conn, $batch);
    if ($decision === 'returned') {
        acg_exec($conn, "UPDATE app_comm_batches SET status = 'returned', return_reason = ?, updated_at = ? WHERE batch_id = ?", 'ssi', [mb_substr(trim($reason), 0, 2000), acg_utc_sql(), $batchId]);
        acg_notify([(int)$batch['prepared_by']], 'Returned for correction', $label . ' was returned: ' . mb_substr(trim($reason), 0, 200), $batchId, [$actorId]);
    } else {
        $count = acg_count_approvals(acg_approvals($conn, $batchId), $hash, (int)$batch['prepared_by']);
        $needCom = max(1, (int)($policy['required_comms_approvals'] ?? ACG_DEFAULT_COMMS_APPROVALS));
        $involved = array_merge($count['selection'], $count['comms'], [(int)$batch['prepared_by']]);
        if (count($count['selection']) >= $needSel && count($count['comms']) >= $needCom) {
            acg_exec($conn, "UPDATE app_comm_batches SET status = 'approved', updated_at = ? WHERE batch_id = ? AND content_hash = ?", 'sis', [acg_utc_sql(), $batchId, $hash]);
            $exclude = (int)($policy['release_independent'] ?? 1) === 1 ? $involved : [$actorId];
            acg_notify(acg_users_with($conn, 'release', $oppId, 'release'), 'Ready to release', $label . ' is fully approved and waiting for release.', $batchId, $exclude);
        } elseif ($kind === 'selection' && $selBefore < $needSel && count($count['selection']) >= $needSel) {
            acg_notify(acg_users_with($conn, 'comms', $oppId, 'communication'), 'Approval needed', $label . ' needs communications approval.', $batchId, $involved);
        }
    }
    acg_audit($conn, $decision === 'approved' ? 'approval_recorded' : 'batch_returned', $actorId, (int)$batch['opportunity_id'], $batchId, null,
        ['kind' => $kind, 'revision' => (int)$batch['revision']] + ($reason !== '' ? ['reason' => mb_substr($reason, 0, 300)] : []));
    return true;
}

/** Explicit release, then immediate dispatch. @return array{ok:bool, errors:string[], sent:int, failed:int, blocked:int} */
function acg_release(mysqli $conn, int $batchId, int $actorId, bool $actorCanRelease): array
{
    $reasons = acg_gate($conn, $batchId, 'release', $actorCanRelease, $actorId);
    $batch = acg_batch($conn, $batchId);
    if (!$reasons && $batch) {
        // Every recipient must be valid at release: no silent skipping.
        $live = acg_live_applications($conn, array_column(acg_recipients($conn, $batchId), 'application_id'));
        foreach (acg_recipients($conn, $batchId) as $r) {
            if ((int)$r['excluded']) {
                continue;
            }
            $p = acg_recipient_problem($r, $live[(int)$r['application_id']] ?? null, (int)$batch['opportunity_id'], !acg_is_general($batch));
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
    $result = acg_dispatch($conn, $batchId, $actorId);
    acg_notify([(int)$batch['prepared_by']], 'Communication released',
        acg_batch_label($conn, $batch) . ": {$result['sent']} sent" . ($result['failed'] ? ", {$result['failed']} failed" : '') . ($result['blocked'] ? ", {$result['blocked']} blocked" : '') . '.',
        $batchId, [$actorId]);
    return $result;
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
        $general = acg_is_general($batch);
        $live = acg_live_applications($conn, [(int)$r['application_id']])[(int)$r['application_id']] ?? null;
        $problem = acg_recipient_problem($r, $live, (int)$batch['opportunity_id'], !$general);
        if (!$general && $problem === null && acg_ledger_status($conn, (int)$r['application_id']) === (string)$r['snapshot_status']) {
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
            if (!$general) {
                appstatus_mark_sent($conn, (int)$r['application_id'], (string)$r['snapshot_status'], $actorId);
            }
            if (!$general && function_exists('nsp_on_application_status_change')) {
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

/** Ledger status for one application, verified or not (stops re-sending). */
function acg_ledger_status(mysqli $conn, int $applicationId): ?string
{
    $row = acg_fetch_one($conn, 'SELECT status FROM application_status_emails WHERE application_id = ?', 'i', [$applicationId]);
    return $row ? (string)$row['status'] : null;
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
        if (!acg_is_general($batch)) {
            appstatus_mark_sent($conn, (int)$r['application_id'], (string)$r['snapshot_status'], $actorId);
        }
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
    $independent = !empty($in['release_independent']) ? 1 : 0;
    $now = acg_utc_sql();
    acg_exec($conn, 'INSERT INTO app_comm_policies (opportunity_id, comms_enabled, required_selection_approvals, required_comms_approvals, timezone, release_independent, closing_at, updated_by, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE comms_enabled = VALUES(comms_enabled), required_selection_approvals = VALUES(required_selection_approvals),
            required_comms_approvals = VALUES(required_comms_approvals), timezone = VALUES(timezone), release_independent = VALUES(release_independent),
            closing_at = VALUES(closing_at), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
        'iiiisisis', [$opportunityId, $enabled, $sel, $com, $tzName, $independent, $closingUtc, $actorId, $now]);
    $details = ['comms_enabled' => $enabled, 'selection' => $sel, 'comms' => $com, 'timezone' => $tzName, 'release_independent' => $independent, 'closing_at_utc' => $closingUtc];

    if ($old) {
        $details['previous'] = [
            'comms_enabled' => (int)$old['comms_enabled'], 'selection' => (int)$old['required_selection_approvals'],
            'comms' => (int)$old['required_comms_approvals'], 'timezone' => $old['timezone'], 'closing_at_utc' => $old['closing_at'],
            'release_independent' => (int)($old['release_independent'] ?? 1),
        ];
        if ($independent < (int)($old['release_independent'] ?? 1)) {
            $details['release_independence_relaxed'] = true;
        }
        if ($sel < (int)$old['required_selection_approvals'] || $com < (int)$old['required_comms_approvals']) {
            $details['approvals_lowered'] = true;
        }
    }
    acg_audit($conn, 'policy_saved', $actorId, $opportunityId, null, null, $details);
    // Named people can also be passed here (tests, scripts); the page uses acg_save_members.
    if (array_key_exists('members', $in)) {
        $r = acg_save_members($conn, $opportunityId, (array)$in['members'], $actorId);
        if ($r !== true) {
            return $r;
        }
    }
    return true;
}

/**
 * Replace the named selection approvers, communications approvers and release
 * officers of an opportunity (empty list = anyone holding the permission).
 * Any active staff member can be named (reviewers and consultants included);
 * being named lets them act in that slot for this opportunity. Newly named
 * people get a bell + push notification. Audited.
 */
function acg_save_members(mysqli $conn, int $opportunityId, array $members, int $actorId): bool|string
{
    if (!acg_opportunity($conn, $opportunityId)) {
        return 'Opportunity not found.';
    }
    $allowed = array_map(static fn($u) => (int)$u['user_id'], acg_assignable_users($conn));
    $clean = [];
    foreach (ACG_MEMBER_KINDS as $kind => $label) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($members[$kind] ?? [])), static fn($i) => $i > 0)));
        foreach ($ids as $id) {
            if (!in_array($id, $allowed, true)) {
                return "Only active staff members can be chosen as {$label}.";
            }
        }
        $clean[$kind] = $ids;
    }
    $old = acg_members($conn, $opportunityId);
    $had = [];
    foreach ($old as $m) {
        $had[$m['kind']][] = (int)$m['user_id'];
    }
    $now = acg_utc_sql();
    acg_exec($conn, 'DELETE FROM app_comm_scope_members WHERE opportunity_id = ?', 'i', [$opportunityId]);
    foreach ($clean as $kind => $ids) {
        foreach ($ids as $uid) {
            acg_exec($conn, 'INSERT INTO app_comm_scope_members (opportunity_id, kind, user_id, added_by, added_at) VALUES (?, ?, ?, ?, ?)',
                'isiis', [$opportunityId, $kind, $uid, $actorId, $now]);
        }
    }
    acg_audit($conn, 'members_assigned', $actorId, $opportunityId, null, null, ['members' => $clean, 'previous_members' => $old]);
    $title = (string)(acg_opportunity($conn, $opportunityId)['opportunity_title'] ?? 'an opportunity');
    foreach ($clean as $kind => $ids) {
        $new = array_diff($ids, $had[$kind] ?? []);
        if ($new) {
            acg_notify($new, 'You were assigned to applicant communications',
                'You are one of the ' . strtolower(ACG_MEMBER_KINDS[$kind]) . ' for ' . $title . '.', $opportunityId, [$actorId],
                'application-communications?opportunity_id=' . $opportunityId, 'app_comm_scope');
        }
    }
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
