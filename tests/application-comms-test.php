<?php
declare(strict_types=1);

/*
| Tests for legacy/includes/application-comms.php (decision communication gate).
| IDs refer to OpenCode_PM_Application_Management_Implementation.md section 9.
|
| Pure logic only:
|   php tests/application-comms-test.php
| With a THROWAWAY database (never the real one; the test creates and fills tables):
|   ACG_TEST_DB_PORT=33999 php -d extension=mysqli tests/application-comms-test.php
|   (optional ACG_TEST_DB_HOST, ACG_TEST_DB_USER, ACG_TEST_DB_PASS, ACG_TEST_DB_NAME)
| No real email is sent: deliveries go to an in-memory fake transport.
*/

$fails = 0;
$passes = 0;
function check(bool $ok, string $label): void
{
    global $fails, $passes;
    if ($ok) {
        $passes++;
        echo "  ok   {$label}\n";
    } else {
        $fails++;
        echo "  FAIL {$label}\n";
    }
}
function has_reason(array $reasons, string $needle): bool
{
    foreach ($reasons as $r) {
        if (stripos($r, $needle) !== false) {
            return true;
        }
    }
    return false;
}

$dbPort = getenv('ACG_TEST_DB_PORT');
if ($dbPort) {
    // Point config.php at the throwaway server before anything loads it.
    define('DB_HOST', getenv('ACG_TEST_DB_HOST') ?: '127.0.0.1');
    define('DB_PORT', (int)$dbPort);
    define('DB_USER', getenv('ACG_TEST_DB_USER') ?: 'root');
    define('DB_PASS', getenv('ACG_TEST_DB_PASS') ?: '');
    define('DB_NAME', getenv('ACG_TEST_DB_NAME') ?: 'acgtest');
}

require_once dirname(__DIR__) . '/legacy/includes/application-comms.php';

$utc = new DateTimeZone('UTC');
$at = fn(string $s) => new DateTimeImmutable($s, $utc);

echo "Pure logic\n";

// T20: deadline boundary in Africa/Kampala (UTC+3). Submissions accepted all of 2026-12-10 local.
$policy = ['comms_enabled' => 1, 'timezone' => 'Africa/Kampala', 'closing_at' => null,
           'required_selection_approvals' => 2, 'required_comms_approvals' => 1];
$opp = ['deadline' => '2026-12-10', 'status' => 'Published'];
$close = acg_effective_close($policy, $opp);
check($close && $close->format('Y-m-d H:i:s') === '2026-12-10 21:00:00', 'T20 close = end of deadline day in scope timezone (21:00 UTC)');
$r1 = acg_evaluate(['policy' => $policy, 'opp' => $opp, 'mode' => 'status', 'now' => $at('2026-12-10 20:59:59')]);
check(has_reason($r1, 'still open'), 'T20 one second before close: blocked');
$r2 = acg_evaluate(['policy' => $policy, 'opp' => $opp, 'mode' => 'status', 'now' => $at('2026-12-10 21:00:00')]);
check(!has_reason($r2, 'still open'), 'T20 at the closing instant: window no longer blocks');

// Cutoff can only delay.
$early = $policy + [];
$early['closing_at'] = '2026-12-01 00:00:00';
check(acg_effective_close($early, $opp) == $close, 'Release cutoff earlier than deadline does not bring release forward');
$late = $policy;
$late['closing_at'] = '2026-12-20 09:00:00';
check(acg_effective_close($late, $opp)->format('Y-m-d H:i') === '2026-12-20 09:00', 'Later release cutoff delays release');

// T05 / T26 fail closed.
check(has_reason(acg_evaluate(['policy' => null, 'opp' => $opp, 'mode' => 'status', 'now' => $at('2027-01-01')]), 'No communication policy'), 'T05 missing policy: blocked');
$off = $policy;
$off['comms_enabled'] = 0;
check(has_reason(acg_evaluate(['policy' => $off, 'opp' => $opp, 'mode' => 'status', 'now' => $at('2027-01-01')]), 'switched off'), 'T05 policy present but not enabled: blocked');
$rolling = ['deadline' => null, 'status' => 'Published'];
check(acg_effective_close($policy, $rolling) === null, 'T26 rolling intake without cutoff: no closing instant');
check(has_reason(acg_evaluate(['policy' => $policy, 'opp' => $rolling, 'mode' => 'status', 'now' => $at('2027-01-01')]), 'No closing date'), 'T26 rolling intake without cutoff: blocked');
check(acg_effective_close(['closing_at' => 'not a date'] + $policy, $opp) === null, 'Unreadable cutoff: fail closed');

// T06 screening not finalised; T13 fingerprint changes when deadline moves.
check(has_reason(acg_evaluate(['policy' => $policy, 'opp' => $opp, 'mode' => 'status', 'now' => $at('2027-01-01')]), 'Screening has not been confirmed'), 'T06 deadline passed, screening not confirmed: blocked');
$fin = $policy + ['screening_finalized_at' => '2026-12-11 08:00:00', 'finalized_fingerprint' => acg_window_fingerprint($policy, $opp)];
check(acg_evaluate(['policy' => $fin, 'opp' => $opp, 'mode' => 'status', 'now' => $at('2027-01-01')]) === [], 'Scope unlocked once deadline passed and screening confirmed');
$extended = ['deadline' => '2026-12-31'] + $opp;
$r = acg_evaluate(['policy' => $fin, 'opp' => $extended, 'mode' => 'status', 'now' => $at('2026-12-15')]);
check(has_reason($r, 'still open') && has_reason($r, 'changed after screening'), 'T13 deadline extended: window open and confirmation void');
$finEarly = ['screening_finalized_at' => '2026-12-10 10:00:00'] + $fin;
check(has_reason(acg_evaluate(['policy' => $finEarly, 'opp' => $opp, 'mode' => 'status', 'now' => $at('2027-01-01')]), 'before the window closed'), 'Screening confirmed before close does not count');

// Approvals: distinct people, preparer excluded, revision-bound (T08, T12).
$H = str_repeat('a', 64);
$OLD = str_repeat('b', 64);
$appr = [
    ['content_hash' => $H, 'kind' => 'selection', 'approver_id' => 7, 'decision' => 'approved'],     // preparer
    ['content_hash' => $H, 'kind' => 'selection', 'approver_id' => 2, 'decision' => 'approved'],
    ['content_hash' => $H, 'kind' => 'communication', 'approver_id' => 2, 'decision' => 'approved'], // same person again
    ['content_hash' => $OLD, 'kind' => 'selection', 'approver_id' => 3, 'decision' => 'approved'],   // old revision
];
$c = acg_count_approvals($appr, $H, 7);
check($c['selection'] === [2] && $c['comms'] === [], 'T08 preparer, repeat approver and old-revision approvals do not count');
$appr[] = ['content_hash' => $H, 'kind' => 'selection', 'approver_id' => 3, 'decision' => 'approved'];
$appr[] = ['content_hash' => $H, 'kind' => 'communication', 'approver_id' => 4, 'decision' => 'approved'];
$c = acg_count_approvals($appr, $H, 7);
check(count($c['selection']) === 2 && $c['comms'] === [4], 'Two distinct selection approvers + one independent communications approver');
$c2 = acg_count_approvals($appr, $OLD, 7);
check(count($c2['selection']) === 1 && $c2['comms'] === [], 'T12 approvals do not carry to another revision');

$batch = ['batch_id' => 1, 'status' => 'approved', 'content_hash' => $H, 'prepared_by' => 7, 'released_by' => null, 'released_hash' => null,
          'outcome_status' => 'Rejected', 'channel' => 'email', 'subject' => 's', 'body' => 'b'];
$base = ['policy' => $fin, 'opp' => $opp, 'batch' => $batch, 'current_hash' => $H, 'approvals' => $appr, 'now' => $at('2027-01-01')];
check(acg_evaluate($base + ['mode' => 'release', 'actor_can_release' => true]) === [], 'T11 all conditions + authorised releaser: release allowed');
check(has_reason(acg_evaluate($base + ['mode' => 'release', 'actor_can_release' => false]), 'not authorised'), 'T09 unauthorised releaser denied');
check(has_reason(acg_evaluate($base + ['mode' => 'dispatch']), 'not been released'), 'T10 approved but not released: no delivery');
check(has_reason(acg_evaluate(['current_hash' => $OLD] + $base + ['mode' => 'release', 'actor_can_release' => true]), 'changed since'), 'T12 content changed after approval: blocked');
$ret = $appr;
$ret[] = ['content_hash' => $H, 'kind' => 'selection', 'approver_id' => 9, 'decision' => 'returned'];
check(has_reason(acg_evaluate(['approvals' => $ret] + $base + ['mode' => 'release', 'actor_can_release' => true]), 'returned'), 'Returned revision blocks release');
check(has_reason(acg_evaluate(['now' => $at('2026-12-10 12:00')] + $base + ['mode' => 'release', 'actor_can_release' => true]), 'still open'), 'T04 release before deadline blocked by the gate itself');
$released = ['status' => 'released', 'released_by' => 5, 'released_hash' => $H] + $batch;
check(acg_evaluate(['batch' => $released] + $base + ['mode' => 'dispatch']) === [], 'Dispatch allowed with valid persisted release');
check(has_reason(acg_evaluate(['batch' => ['released_hash' => $OLD] + $released] + $base + ['mode' => 'dispatch']), 'release authorisation'), 'Dispatch needs a release bound to this revision');
check(has_reason(acg_evaluate(['batch' => ['status' => 'cancelled'] + $released] + $base + ['mode' => 'dispatch']), 'cancelled'), 'Cancelled batch never dispatches');

// Hash covers content and audience; excluded rows do not count.
$rcp = [['application_id' => 1, 'email' => 'a@x.org', 'snapshot_status' => 'Rejected'], ['application_id' => 2, 'email' => 'b@x.org', 'snapshot_status' => 'Rejected']];
$h1 = acg_content_hash($batch, $rcp);
check($h1 !== acg_content_hash(['subject' => 's2'] + $batch, $rcp), 'Hash changes with subject');
check($h1 !== acg_content_hash($batch, [$rcp[0]]), 'Hash changes with audience');
check($h1 === acg_content_hash($batch, array_reverse($rcp)), 'Hash independent of row order');
$rcpx = $rcp;
$rcpx[1]['excluded'] = 1;
check(acg_content_hash($batch, $rcpx) === acg_content_hash($batch, [$rcp[0]]), 'Excluded recipient leaves the approved audience');

// T15 / T25 recipient validation.
$rec = ['application_id' => 1, 'email' => 'a@x.org', 'snapshot_status' => 'Rejected'];
$live = ['application_id' => 1, 'opportunity_id' => 10, 'status' => 'Rejected', 'email' => 'a@x.org'];
check(acg_recipient_problem($rec, $live, 10) === null, 'Valid recipient passes');
check(acg_recipient_problem($rec, ['opportunity_id' => 11] + $live, 10) !== null, 'T25 application from another opportunity blocked');
check(acg_recipient_problem($rec, ['status' => 'Accepted'] + $live, 10) !== null, 'Status changed after approval blocked');
check(acg_recipient_problem(['email' => 'nope'] + $rec, ['email' => 'nope'] + $live, 10) !== null, 'T15 invalid email blocked');
check(acg_recipient_problem($rec, ['email' => 'other@x.org'] + $live, 10) !== null, 'Email changed after approval blocked');
check(acg_recipient_problem($rec, null, 10) !== null, 'Deleted application blocked');

// T16 applicant view.
check(acg_public_status('Rejected', null) === 'Under Review', 'T16 unreleased rejection shows Under Review');
check(acg_public_status('Accepted', 'Shortlisted') === 'Shortlisted', 'T16 newer unreleased outcome shows last released one');
check(acg_public_status('Rejected', 'Rejected') === 'Rejected', 'Released outcome is shown');
check(acg_public_status('Submitted', null) === 'Submitted' && acg_public_status('Withdrawn', null) === 'Withdrawn', 'Non-decision statuses unchanged');
$row = acg_applicant_row(['status' => 'Rejected', 'reviewer_notes' => 'weak', 'rejection_reason' => 'x', 'score' => 40, 'avg_score' => 4, 'reviewer_name' => 'R', 'reviewer_email' => 'r@x'], null);
check($row['status'] === 'Under Review' && $row['reviewer_notes'] === null && $row['rejection_reason'] === null && $row['score'] === null
    && $row['avg_score'] === null && $row['reviewer_name'] === null && $row['reviewer_email'] === null, 'T16 internal notes, reasons, scores and reviewer hidden from applicant');

// Template rendering escapes applicant-controlled data.
$html = acg_fill("Dear {name},\n\nHello", ['name' => '<script>x</script>'], true);
check(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'Placeholders are HTML-escaped');
check(str_contains(acg_fill('{name} <b>', ['name' => 'A'], true), '&lt;b&gt;'), 'Template markup is escaped');

// Independent release (policy default) and named people.
$relIn = $base + ['mode' => 'release', 'actor_can_release' => true];
check(has_reason(acg_evaluate(['actor_id' => 2] + $relIn), 'did not prepare or approve'), 'An approver cannot also release (independent release)');
check(has_reason(acg_evaluate(['actor_id' => 7] + $relIn), 'did not prepare or approve'), 'The preparer cannot release (independent release)');
check(acg_evaluate(['actor_id' => 5] + $relIn) === [], 'Someone outside the approval chain can release');
check(acg_evaluate(['actor_id' => 2, 'policy' => ['release_independent' => 0] + $fin] + $relIn) === [], 'Policy can relax independent release (audited)');
$mem = [['kind' => 'release', 'user_id' => 6], ['kind' => 'selection', 'user_id' => 2]];
check(acg_scope_allows($mem, 'release', 6) && !acg_scope_allows($mem, 'release', 5), 'Named release officers: only they may release');
check(acg_scope_allows($mem, 'communication', 99), 'No names for a slot: anyone with the permission');
check(has_reason(acg_evaluate(['actor_id' => 5, 'members' => $mem] + $relIn), 'release officers named'), 'T25 release by someone not named for this opportunity: denied');

// General (non-decision) messages.
$gen = ['outcome_status' => ACG_GENERAL] + $batch;
check(acg_need_selection($fin, $gen) === 0 && acg_need_selection($fin, $batch) === 2, 'General message needs no selection approvals');
$genIn = ['batch' => $gen, 'policy' => null, 'opp' => ['deadline' => '2030-01-01', 'status' => 'Published'],
          'approvals' => [['content_hash' => $H, 'kind' => 'communication', 'approver_id' => 4, 'decision' => 'approved']],
          'now' => $at('2026-12-15'), 'mode' => 'release', 'actor_can_release' => true, 'actor_id' => 5, 'current_hash' => $H];
check(acg_evaluate($genIn) === [], 'General message: releasable while the window is open and without a policy');
check(has_reason(acg_evaluate(['approvals' => []] + $genIn), 'Communications approvals'), 'General message still needs independent approval');
check(has_reason(acg_evaluate(['actor_can_release' => false] + $genIn), 'not authorised'), 'General message still needs an authorised release');
check(acg_recipient_problem($rec, ['status' => 'Accepted'] + $live, 10, false) === null, 'General message ignores status changes but not scope/email');

require_once dirname(__DIR__) . '/legacy/includes/notification-links.php';
check(ims_notification_link('app_comm_batch', 7) === ['application-communications?batch_id=7', 'Open communication'], 'Bell notifications link to the communication');
check(acg_public_status('shortlisted', null) === 'Under Review' && acg_public_status('REJECTED', null) === 'Under Review', 'Lowercase/uppercase decision statuses are hidden too (production data)');
check(acg_is_decision_status(' accepted ') && !acg_is_decision_status('under review'), 'Decision status check ignores case');
check(ACG_PERMS['assign'][1] === ['Administrator', 'Programs Lead', 'Program Director', 'Chief of Operations'], 'Admin, Programs Lead, Program Director and Chief of Operations can assign people');
$memX = [['kind' => 'communication', 'user_id' => 13]];
check(acg_slot_ok($memX, 'communication', 13, false), 'Assigned person may act without the role permission');
check(!acg_slot_ok($memX, 'communication', 4, true), 'Once people are assigned, others with the permission may not act');
check(acg_slot_ok($memX, 'release', 5, true) && !acg_slot_ok($memX, 'release', 13, false), 'Unassigned step: the role permission decides');

// Web Push: VAPID JWT is a valid ES256 signature by the site key.
[$k, $kcfg] = wp_new_ec_key();
check($k !== false, 'Push: P-256 key can be generated on this PHP');
openssl_pkey_export($k, $pemT, null, $kcfg);
$jwt = wp_jwt('https://fcm.googleapis.com', $pemT, 'mailto:a@b.c', 1000);
[$jh, $jb, $js] = explode('.', (string)$jwt) + ['', '', ''];
$raw = base64_decode(strtr($js, '-_', '+/'));
$derInt = static function (string $i): string { $i = ltrim($i, "\0"); if ($i === '' || ord($i[0]) & 0x80) $i = "\0" . $i; return "\x02" . chr(strlen($i)) . $i; };
$seq = $derInt(substr($raw, 0, 32)) . $derInt(substr($raw, 32));
$pub = openssl_pkey_get_public(openssl_pkey_get_details($k)['key']);
check(strlen($raw) === 64 && openssl_verify($jh . '.' . $jb, "\x30" . chr(strlen($seq)) . $seq, $pub, OPENSSL_ALGO_SHA256) === 1, 'Push: VAPID JWT signature verifies (ES256)');
check(json_decode(base64_decode(strtr($jb, '-_', '+/')), true) === ['aud' => 'https://fcm.googleapis.com', 'exp' => 1000 + 43200, 'sub' => 'mailto:a@b.c'], 'Push: JWT claims (audience, 12h expiry, contact)');

/* ==================================================================
   DATABASE SCENARIO (throwaway DB only)
================================================================== */
if (!$dbPort) {
    echo "\nDatabase scenario skipped (set ACG_TEST_DB_PORT to a THROWAWAY MySQL).\n";
} else {
    echo "\nDatabase scenario\n";
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $conn->query('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '`');
    $conn->select_db(DB_NAME);
    $conn->query("SET time_zone = '+03:00'");
    foreach (['app_comm_policies', 'app_comm_batches', 'app_comm_recipients', 'app_comm_approvals', 'app_comm_audit',
              'app_comm_scope_members', 'notifications', 'push_subscriptions', 'push_queue', 'push_vapid', 'application_status_emails', 'applications', 'application_opportunities', 'users'] as $t) {
        $conn->query("DROP TABLE IF EXISTS `{$t}`");
    }
    $conn->query('CREATE TABLE users (user_id INT PRIMARY KEY, full_name VARCHAR(100), email VARCHAR(100), role VARCHAR(50), is_active TINYINT DEFAULT 1)');
    $conn->query('CREATE TABLE notifications (notification_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, title VARCHAR(255), message TEXT, type VARCHAR(20),
        reference_id INT, reference_type VARCHAR(50), is_read TINYINT DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
    $conn->query("CREATE TABLE application_opportunities (opportunity_id INT PRIMARY KEY, opportunity_title VARCHAR(200), deadline DATE NULL, status VARCHAR(20))");
    $conn->query("CREATE TABLE applications (application_id INT PRIMARY KEY, opportunity_id INT, status VARCHAR(30), startup_name VARCHAR(100),
        email VARCHAR(100), contact_person VARCHAR(100), submitted_by INT NULL, reviewer_notes TEXT NULL, rejection_reason TEXT NULL, score DECIMAL(5,2) NULL)");
    // Default-role mapping (no ims_permissions table): 2,3 select; 4 approves comms; 5 releases.
    $conn->query("INSERT INTO users (user_id, full_name, email, role) VALUES (1,'Preparer','p@x.org','Programs Lead'),(2,'Approver Two','a2@x.org','Programs Lead'),
        (3,'Approver Three','a3@x.org','Program Director'),(4,'Comms','c@x.org','Program Director'),(5,'Release','r@x.org','Executive Director'),(6,'Officer Six','o6@x.org','Executive Director'),
        (12,'Applicant User','ap@x.org','Applicant'),(13,'Reviewer Rae','rv@x.org','Reviewer'),(14,'Consultant Cy','cy@x.org','Consultant')");
    $yesterday = (new DateTimeImmutable('yesterday', new DateTimeZone('Africa/Kampala')))->format('Y-m-d');
    $future = (new DateTimeImmutable('+10 days', new DateTimeZone('Africa/Kampala')))->format('Y-m-d');
    $conn->query("INSERT INTO application_opportunities VALUES (10,'Cohort Programme A','{$yesterday}','Published'),(20,'Programme B','{$future}','Published'),
        (30,'Rolling Call',NULL,'Published'),(40,'Brand New Call','{$future}','Draft')");
    // T18: an outcome emailed under the old system, recorded in the ledger as it exists in
    // production today (no verified column yet).
    $conn->query("INSERT INTO applications VALUES (5,10,'Rejected','Historic Co','h@x.org','Hist',NULL,NULL,'old reason',NULL)");
    $conn->query('CREATE TABLE application_status_emails (application_id INT NOT NULL PRIMARY KEY, status VARCHAR(50) NOT NULL, sent_at DATETIME NOT NULL, sent_by INT NULL)');
    $conn->query("INSERT INTO application_status_emails VALUES (5, 'Rejected', NOW(), NULL)");

    check(acg_ensure_schema($conn), 'Schema created (additive)');
    $conn->query("INSERT INTO applications VALUES
        (1,10,'Rejected','Alpha','alpha@x.org','Alice',NULL,'internal note','weak market',41),
        (2,10,'Rejected','Beta','beta@x.org','Bob',NULL,NULL,'x',NULL),
        (3,10,'Accepted','Gamma','gamma@x.org','Gina',NULL,NULL,NULL,NULL),
        (4,10,'Rejected','Delta','','Dan',NULL,NULL,'x',NULL),
        (6,20,'Rejected','Epsilon','eps@x.org','Eve',NULL,NULL,'x',NULL),
        (7,30,'Accepted','Zeta','zeta@x.org','Zed',NULL,NULL,NULL,NULL),
        (9,10,'Shortlisted','Iota','iota@x.org','Ivy',NULL,NULL,NULL,NULL)");
    // An outcome seeded without evidence of delivery (what a fresh ledger records).
    $conn->query("INSERT INTO application_status_emails (application_id, status, sent_at, sent_by, verified) VALUES (9, 'Shortlisted', NOW(), NULL, 0)");
    $notes = fn(int $uid): int => (int)acg_fetch_one($conn, "SELECT COUNT(*) n FROM notifications WHERE user_id = ? AND reference_type = 'app_comm_batch'", 'i', [$uid])['n'];

    $sent = [];
    $failOnce = ['beta@x.org' => true];
    $GLOBALS['acg_transport'] = function (string $to, string $subject, string $html, string $alt) use (&$sent, &$failOnce) {
        if (!empty($failOnce[$to])) {
            unset($failOnce[$to]);
            return 'SMTP timeout';
        }
        $sent[] = $to;
        return true;
    };

    // T18 historical records preserved and not re-sent; T01/T02/T16 internal only.
    $del = acg_delivered_statuses($conn, [1, 5]);
    check(($del[5] ?? null) === 'Rejected' && !isset($del[1]), 'T18 historical outcome kept as delivered; new decision is not');
    check(!isset(acg_delivered_statuses($conn, [9])[9]), 'Unverified seeded outcome hidden from the applicant');
    check(acg_eligible_applications($conn, 10, 'Shortlisted') === [], 'Unverified seeded outcome is never offered for sending');
    check(array_column(acg_unverified($conn, 10), 'application_id') == [9], 'Unverified outcome listed for staff review');
    $rows = acg_applicant_rows($conn, [['application_id' => 1, 'status' => 'Rejected', 'reviewer_notes' => 'internal note', 'score' => 41],
                                        ['application_id' => 5, 'status' => 'Rejected']]);
    check($rows[0]['status'] === 'Under Review' && $rows[0]['reviewer_notes'] === null && $rows[1]['status'] === 'Rejected', 'T01/T16 applicant sees Under Review; historic outcome still visible');
    check($sent === [], 'T01/T02 recording outcomes sends nothing');

    // T23 new scope starts blocked; T19 independent scopes.
    check(has_reason(acg_scope_lock($conn, 40), 'No communication policy'), 'T23 new opportunity: blocked with no configuration');

    $b = acg_create_batch($conn, 10, 'Rejected', 'Update on your application: {opportunity}', "Dear {name},\n\nThank you for applying.", 1);
    check(is_int($b), 'Draft communication created');
    $rc = acg_recipients($conn, (int)$b);
    check(count($rc) === 3 && !in_array(5, array_map('intval', array_column($rc, 'application_id')), true), 'Recipients: undelivered Rejected of this scope only (historic one excluded)');
    check(acg_create_batch($conn, 10, 'Rejected', 's', 'b', 1) !== 0 && !is_int(acg_create_batch($conn, 10, 'Rejected', 's', 'b', 1)), 'No second live batch for the same applicants');

    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'No communication policy') && $sent === [], 'T04/T05 release without policy blocked');

    check(acg_save_policy($conn, 10, ['comms_enabled' => 1, 'required_selection_approvals' => 2, 'required_comms_approvals' => 1, 'timezone' => 'Africa/Kampala', 'release_independent' => 1], 99) === true, 'Policy saved');
    check(acg_save_policy($conn, 20, ['comms_enabled' => 1, 'required_selection_approvals' => 2, 'required_comms_approvals' => 1, 'timezone' => 'Africa/Kampala'], 99) === true, 'Policy saved for scope B');
    check(is_string(acg_finalize_screening($conn, 20, 99)), 'T19 scope B screening cannot be confirmed while its window is open');
    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'Screening has not been confirmed'), 'T06 screening not confirmed: blocked');
    check(acg_finalize_screening($conn, 10, 99) === true, 'Screening confirmed for scope A');

    check(acg_submit($conn, (int)$b, 1) === true, 'Submitted for approval');
    check($notes(2) === 1 && $notes(3) === 1 && $notes(1) === 0 && $notes(4) === 1, 'Selection approvers notified on submit (not the preparer)');
    $w2 = acg_waiting_for($conn, 2, ['selection' => true, 'comms' => false, 'release' => false]);
    check(count($w2) === 1 && $w2[0]['needs'] === 'Approve selection decisions', 'Waiting list: selection approver sees the draft');
    check(acg_waiting_for($conn, 1, ['selection' => true, 'comms' => true, 'release' => true]) === [], 'Waiting list: preparer is not asked to approve own draft');
    $bt = acg_batch($conn, (int)$b);
    $H = (string)$bt['content_hash'];
    check(is_string(acg_decide($conn, (int)$b, 'selection', 'approved', 1, $H)), 'T08 preparer cannot approve');
    check(acg_decide($conn, (int)$b, 'selection', 'approved', 2, $H) === true, 'First selection approval');
    check(is_string(acg_decide($conn, (int)$b, 'communication', 'approved', 2, $H)), 'T08 same person cannot fill a second slot');
    check(is_string(acg_decide($conn, (int)$b, 'communication', 'approved', 4, $H)), 'Communications approval waits for selection approvals');
    check(is_string(acg_decide($conn, (int)$b, 'selection', 'approved', 3, str_repeat('0', 64))), 'Approval of a revision the approver did not see is refused');
    check(acg_decide($conn, (int)$b, 'selection', 'approved', 3, $H) === true, 'Second distinct selection approval');
    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'Communications approvals'), 'T07 approvals incomplete: blocked');
    $n5 = $notes(5); $n3 = $notes(3);
    check(acg_decide($conn, (int)$b, 'communication', 'approved', 4, $H) === true, 'Independent communications approval');
    check(acg_batch($conn, (int)$b)['status'] === 'approved', 'Batch approved');
    check($notes(5) === $n5 + 1 && $notes(3) === $n3, 'Release officers notified when fully approved (approvers are not)');
    $w5 = acg_waiting_for($conn, 5, ['selection' => false, 'comms' => false, 'release' => true]);
    check(count($w5) === 1 && $w5[0]['needs'] === 'Ready to release', 'Waiting list: release officer sees it');
    check(acg_waiting_for($conn, 3, ['selection' => true, 'comms' => true, 'release' => true]) === [], 'Waiting list: an approver is not offered the release');
    $r = acg_release($conn, (int)$b, 3, true);
    check(!$r['ok'] && has_reason($r['errors'], 'did not prepare or approve'), 'Approver cannot release (independent release)');
    check($sent === [], 'T10 fully approved, not released: nothing sent');

    $r = acg_release($conn, (int)$b, 5, false);
    check(!$r['ok'] && has_reason($r['errors'], 'not authorised'), 'T09 unauthorised release denied');
    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'No valid email'), 'T15 invalid recipient blocks release and is named');

    // T12: excluding the invalid recipient is a new revision; approvals void.
    check(acg_update_batch($conn, (int)$b, 'Update on your application: {opportunity}', "Dear {name},\n\nThank you for applying.", [4], 1) === true, 'Invalid recipient excluded');
    $bt = acg_batch($conn, (int)$b);
    check($bt['status'] === 'draft' && (int)$bt['revision'] === 2 && $bt['content_hash'] !== $H, 'T12 edit -> new revision back in draft');
    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'Selection approvals: 0'), 'T12 earlier approvals no longer count');
    $H2 = (string)$bt['content_hash'];
    acg_submit($conn, (int)$b, 1);
    acg_decide($conn, (int)$b, 'selection', 'approved', 2, $H2);
    acg_decide($conn, (int)$b, 'selection', 'approved', 3, $H2);
    acg_decide($conn, (int)$b, 'communication', 'approved', 4, $H2);

    // T13: extend deadline before release -> blocked; restore -> allowed again.
    $conn->query("UPDATE application_opportunities SET deadline = '{$future}' WHERE opportunity_id = 10");
    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'still open') && $sent === [], 'T13 deadline extended: release blocked');
    $conn->query("UPDATE application_opportunities SET deadline = '{$yesterday}' WHERE opportunity_id = 10");

    // T21 one provider failure; T11 right recipients only.
    $r = acg_release($conn, (int)$b, 5, true);
    check($r['sent'] === 1 && $r['failed'] === 1, 'T21 provider failure recorded per recipient (1 sent, 1 failed)');
    check($sent === ['alpha@x.org'], 'T11 only the approved, valid recipient received it');
    check(acg_batch($conn, (int)$b)['status'] === 'partially_sent', 'Batch shows partly sent');
    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && count($sent) === 1, 'T14 second release click does nothing');
    $r = acg_retry_failed($conn, (int)$b, 5);
    check($r['sent'] === 1 && $sent === ['alpha@x.org', 'beta@x.org'], 'T21 deliberate retry delivers the failed one once');
    check(acg_batch($conn, (int)$b)['status'] === 'sent', 'Batch sent');
    $r = acg_dispatch($conn, (int)$b, 5);
    check($r['sent'] === 0 && count($sent) === 2, 'T14 repeated dispatch sends nothing twice');
    $rows = acg_applicant_rows($conn, [['application_id' => 1, 'status' => 'Rejected'], ['application_id' => 3, 'status' => 'Accepted']]);
    check($rows[0]['status'] === 'Rejected' && $rows[1]['status'] === 'Under Review', 'T16 outcome visible after delivery only; others still hidden');
    $again = array_map('intval', array_column(acg_eligible_applications($conn, 10, 'Rejected'), 'application_id'));
    check($again === [4], 'Delivered applicants are not offered again; the excluded (unemailed) one is');

    // T22 / T14 stuck 'sending', reopening after release, cross-scope move.
    $b2 = acg_create_batch($conn, 10, 'Accepted', 'Congratulations: {opportunity}', "Dear {name},\n\nWelcome.", 1);
    $H3 = (string)acg_batch($conn, (int)$b2)['content_hash'];
    acg_submit($conn, (int)$b2, 1);
    acg_decide($conn, (int)$b2, 'selection', 'approved', 2, $H3);
    acg_decide($conn, (int)$b2, 'selection', 'approved', 3, $H3);
    acg_decide($conn, (int)$b2, 'communication', 'approved', 4, $H3);
    acg_reopen_screening($conn, 10, 99);
    $r = acg_release($conn, (int)$b2, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'Screening has not been confirmed'), 'T22 screening reopened: release blocked');
    acg_finalize_screening($conn, 10, 99);

    // Simulate: released, then screening reopened while a message is still pending.
    $conn->query("UPDATE app_comm_batches SET status = 'released', released_by = 5, released_at = UTC_TIMESTAMP(), released_hash = '{$H3}' WHERE batch_id = " . (int)$b2);
    acg_reopen_screening($conn, 10, 99);
    $r = acg_dispatch($conn, (int)$b2, 5);
    $bt2 = acg_batch($conn, (int)$b2);
    check($r['sent'] === 0 && $bt2['status'] === 'approved' && $bt2['released_hash'] === null, 'T22 queued message blocked and release revoked (explicit re-release needed)');
    acg_finalize_screening($conn, 10, 99);

    // T25 application moved to another scope after approval.
    $conn->query('UPDATE applications SET opportunity_id = 20 WHERE application_id = 3');
    $r = acg_release($conn, (int)$b2, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'another opportunity'), 'T25 recipient now in another scope: blocked');
    $conn->query('UPDATE applications SET opportunity_id = 10 WHERE application_id = 3');

    // Stuck send: never resent automatically; reconcile only when stale.
    $conn->query("UPDATE app_comm_batches SET status = 'released', released_by = 5, released_at = UTC_TIMESTAMP(), released_hash = '{$H3}' WHERE batch_id = " . (int)$b2);
    $conn->query("UPDATE app_comm_recipients SET delivery_status = 'sending', claimed_at = UTC_TIMESTAMP() WHERE batch_id = " . (int)$b2);
    $before = count($sent);
    acg_dispatch($conn, (int)$b2, 5);
    check(count($sent) === $before, 'T14/T21 a row already sending is not sent again');
    $rid = (int)acg_recipients($conn, (int)$b2)[0]['recipient_id'];
    check(is_string(acg_reconcile($conn, $rid, 'failed', 5)), 'Reconcile refused while the send may still be in flight');
    $conn->query("UPDATE app_comm_recipients SET claimed_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE recipient_id = {$rid}");
    check(acg_reconcile($conn, $rid, 'sent', 5) === true, 'Stale send reconciled as delivered');
    check(count($sent) === $before && (acg_delivered_statuses($conn, [3])[3] ?? null) === 'Accepted', 'Reconciled as sent: recorded, not resent');

    // T26 rolling call: blocked until a cutoff is set.
    acg_save_policy($conn, 30, ['comms_enabled' => 1, 'required_selection_approvals' => 1, 'required_comms_approvals' => 1, 'timezone' => 'Africa/Kampala'], 99);
    check(has_reason(acg_scope_lock($conn, 30), 'No closing date'), 'T26 rolling call without cutoff: blocked');
    $past = (new DateTimeImmutable('-1 hour', new DateTimeZone('Africa/Kampala')))->format('Y-m-d\TH:i');
    acg_save_policy($conn, 30, ['comms_enabled' => 1, 'required_selection_approvals' => 1, 'required_comms_approvals' => 1, 'timezone' => 'Africa/Kampala', 'closing_local' => $past], 99);
    check(acg_finalize_screening($conn, 30, 99) === true && acg_scope_lock($conn, 30) === [], 'T26 authorised cutoff set: scope can be unlocked');
    check(has_reason(acg_scope_lock($conn, 20), 'still open'), 'T19 scope B still locked while A and C are released');

    // Push alerts: user 3 and 6 have subscribed devices; user 6 has an expired one too.
    $pushes = [];
    $GLOBALS['wp_transport'] = function (string $endpoint, array $headers) use (&$pushes) {
        $pushes[] = [$endpoint, $headers];
        return str_contains($endpoint, 'expired') ? 410 : 201;
    };
    check(wp_subscribe($conn, 3, 'https://fcm.googleapis.com/fcm/send/dev3', 'UA') === true, 'Push: device subscribed');
    check(is_string(wp_subscribe($conn, 3, 'http://insecure.example/x')), 'Push: non-HTTPS endpoint refused');
    wp_subscribe($conn, 6, 'https://updates.push.services.mozilla.com/wpush/v2/dev6');
    wp_subscribe($conn, 6, 'https://updates.push.services.mozilla.com/wpush/v2/expired');
    check(acg_save_members($conn, 20, ['release' => [12]], 99) !== true, 'Applicants cannot be assigned');
    $asg = array_column(acg_assignable_users($conn), 'role', 'user_id');
    check(isset($asg[13], $asg[14], $asg[1]) && !isset($asg[12]), 'Assignable list: staff, reviewers and consultants, not applicants');
    // Rolling call (30): a reviewer named as communications approver is the one notified and listed.
    check(acg_save_members($conn, 30, ['communication' => [13]], 99) === true, 'Reviewer can be assigned as communications approver');
    check(acg_users_with($conn, 'comms', 30, 'communication') === [13], 'Named reviewer replaces role holders for that step');
    check(acg_named_opportunities($conn, 13) === [30], 'Assigned reviewer gets access to that opportunity only');

    // Named approvers per opportunity (scope B): only user 3 may approve selection.
    check(acg_save_policy($conn, 20, ['comms_enabled' => 1, 'required_selection_approvals' => 1, 'required_comms_approvals' => 1, 'timezone' => 'Africa/Kampala',
        'release_independent' => 1, 'members' => ['selection' => [3], 'release' => [6]]], 99) === true, 'Named approvers saved for scope B');
    $conn->query("INSERT INTO applications VALUES (11,20,'Accepted','Kappa','kappa@x.org','Kim',NULL,NULL,NULL,NULL)");
    $bB = acg_create_batch($conn, 20, 'Accepted', 's', 'b {name}', 1);
    acg_submit($conn, (int)$bB, 1);
    $HB = (string)acg_batch($conn, (int)$bB)['content_hash'];
    $to = array_map(fn($p) => $p[0], $pushes);
    check(in_array('https://fcm.googleapis.com/fcm/send/dev3', $to, true) && count(array_keys($to, 'https://fcm.googleapis.com/fcm/send/dev3')) === 2,
        'Push: user 3 alerted when assigned and when the draft needs approval');
    check(str_starts_with(implode("\n", $pushes[0][1]), 'TTL: ') && preg_match('/Authorization: vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=[\w-]{87}/', implode("\n", $pushes[0][1])) === 1,
        'Push: VAPID authorization header sent');
    check((int)acg_fetch_one($conn, "SELECT COUNT(*) n FROM push_subscriptions WHERE endpoint LIKE '%expired'", '', [])['n'] === 0, 'Push: expired subscription (410) removed');
    check(!in_array(2, array_map('intval', array_column(acg_fetch_all($conn, 'SELECT user_id FROM push_queue'), 'user_id')), true), 'Push: unassigned approver not alerted for scope B');
    $pend = wp_take_pending($conn, 3);
    check(count($pend) === 2 && $pend[1]['url'] === 'application-communications?batch_id=' . (int)$bB . '#batch', 'Push: service worker gets the alert text and link');
    check(wp_take_pending($conn, 3) === [], 'Push: alerts are handed out once');
    check(is_string(acg_decide($conn, (int)$bB, 'selection', 'approved', 2, $HB)), 'T25 approver not named for this opportunity is refused');
    check(acg_decide($conn, (int)$bB, 'selection', 'approved', 3, $HB) === true, 'Named approver accepted');

    // General message: reveals no outcome; allowed while scope B is still open.
    $before = count($sent);
    check(!is_int(acg_create_batch($conn, 20, ACG_GENERAL, 'Documents needed', 'Please send your certificate.', 1)), 'General message needs chosen recipients');
    $g = acg_create_batch($conn, 20, ACG_GENERAL, 'Documents needed: {opportunity}', "Dear {name},\n\nPlease send your certificate.", 1, [6]);
    check(is_int($g), 'General message drafted');
    acg_submit($conn, (int)$g, 1);
    $HG = (string)acg_batch($conn, (int)$g)['content_hash'];
    check(is_string(acg_decide($conn, (int)$g, 'selection', 'approved', 3, $HG)), 'General message has no selection step');
    check(acg_decide($conn, (int)$g, 'communication', 'approved', 4, $HG) === true && acg_batch($conn, (int)$g)['status'] === 'approved', 'General message approved by communications approver');
    $r = acg_release($conn, (int)$g, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'release officers named'), 'Scope B release only by its named officer');
    $r = acg_release($conn, (int)$g, 6, true);
    check($r['sent'] === 1 && count($sent) === $before + 1 && end($sent) === 'eps@x.org', 'General message delivered while the window is open');
    check(!isset(acg_delivered_statuses($conn, [6])[6]) && acg_applicant_rows($conn, [['application_id' => 6, 'status' => 'Rejected']])[0]['status'] === 'Under Review',
        'General message changes nothing the applicant sees (outcome still hidden)');

    // Resolve the unverified outcome.
    check(acg_resolve_unverified($conn, 10, [9], 'told', 6) === true && (acg_delivered_statuses($conn, [9])[9] ?? null) === 'Shortlisted', 'Confirmed as told: applicant now sees it');

    // Cancel stops unsent messages.
    $conn->query("INSERT INTO applications VALUES (8,10,'Waitlisted','Eta','eta@x.org','Ed',NULL,NULL,NULL,NULL)");
    $b3 = acg_create_batch($conn, 10, 'Waitlisted', 's {name}', 'b', 1);
    check(acg_cancel($conn, (int)$b3, 1) === true && acg_dispatch($conn, (int)$b3, 5)['sent'] === 0, 'Cancelled communication never delivers');

    // Audit trail.
    $events = array_column(acg_fetch_all($conn, 'SELECT DISTINCT event FROM app_comm_audit'), 'event');
    foreach (['policy_saved', 'screening_finalized', 'batch_created', 'approval_recorded', 'batch_revised', 'release_denied', 'batch_released',
              'recipient_sent', 'recipient_failed', 'dispatch_blocked', 'recipient_reconciled', 'batch_cancelled', 'legacy_outcome_confirmed', 'members_assigned'] as $ev) {
        check(in_array($ev, $events, true), "Audit records {$ev}");
    }
    $pii = acg_fetch_one($conn, "SELECT COUNT(*) n FROM app_comm_audit WHERE details LIKE '%@%'", '', []);
    check((int)$pii['n'] === 0, 'Audit details carry no email addresses');
}

echo "\n{$passes} passed, {$fails} failed\n";
exit($fails ? 1 : 0);
