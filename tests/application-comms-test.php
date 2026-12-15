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
    define('DB_PORT', $dbPort);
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
              'application_status_emails', 'applications', 'application_opportunities', 'users'] as $t) {
        $conn->query("DROP TABLE IF EXISTS `{$t}`");
    }
    $conn->query('CREATE TABLE users (user_id INT PRIMARY KEY, full_name VARCHAR(100), email VARCHAR(100))');
    $conn->query("CREATE TABLE application_opportunities (opportunity_id INT PRIMARY KEY, opportunity_title VARCHAR(200), deadline DATE NULL, status VARCHAR(20))");
    $conn->query("CREATE TABLE applications (application_id INT PRIMARY KEY, opportunity_id INT, status VARCHAR(30), startup_name VARCHAR(100),
        email VARCHAR(100), contact_person VARCHAR(100), submitted_by INT NULL, reviewer_notes TEXT NULL, rejection_reason TEXT NULL, score DECIMAL(5,2) NULL)");
    $conn->query("INSERT INTO users VALUES (1,'Preparer','p@x.org'),(2,'Approver Two','a2@x.org'),(3,'Approver Three','a3@x.org'),(4,'Comms','c@x.org'),(5,'Release','r@x.org')");
    $yesterday = (new DateTimeImmutable('yesterday', new DateTimeZone('Africa/Kampala')))->format('Y-m-d');
    $future = (new DateTimeImmutable('+10 days', new DateTimeZone('Africa/Kampala')))->format('Y-m-d');
    $conn->query("INSERT INTO application_opportunities VALUES (10,'Cohort Programme A','{$yesterday}','Published'),(20,'Programme B','{$future}','Published'),
        (30,'Rolling Call',NULL,'Published'),(40,'Brand New Call','{$future}','Draft')");
    // T18: an outcome emailed under the old system before the ledger existed.
    $conn->query("INSERT INTO applications VALUES (5,10,'Rejected','Historic Co','h@x.org','Hist',NULL,NULL,'old reason',NULL)");

    check(acg_ensure_schema($conn), 'Schema created (additive)');
    $conn->query("INSERT INTO applications VALUES
        (1,10,'Rejected','Alpha','alpha@x.org','Alice',NULL,'internal note','weak market',41),
        (2,10,'Rejected','Beta','beta@x.org','Bob',NULL,NULL,'x',NULL),
        (3,10,'Accepted','Gamma','gamma@x.org','Gina',NULL,NULL,NULL,NULL),
        (4,10,'Rejected','Delta','','Dan',NULL,NULL,'x',NULL),
        (6,20,'Rejected','Epsilon','eps@x.org','Eve',NULL,NULL,'x',NULL),
        (7,30,'Accepted','Zeta','zeta@x.org','Zed',NULL,NULL,NULL,NULL)");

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

    check(acg_save_policy($conn, 10, ['comms_enabled' => 1, 'required_selection_approvals' => 2, 'required_comms_approvals' => 1, 'timezone' => 'Africa/Kampala'], 99) === true, 'Policy saved');
    check(acg_save_policy($conn, 20, ['comms_enabled' => 1, 'required_selection_approvals' => 2, 'required_comms_approvals' => 1, 'timezone' => 'Africa/Kampala'], 99) === true, 'Policy saved for scope B');
    check(is_string(acg_finalize_screening($conn, 20, 99)), 'T19 scope B screening cannot be confirmed while its window is open');
    $r = acg_release($conn, (int)$b, 5, true);
    check(!$r['ok'] && has_reason($r['errors'], 'Screening has not been confirmed'), 'T06 screening not confirmed: blocked');
    check(acg_finalize_screening($conn, 10, 99) === true, 'Screening confirmed for scope A');

    check(acg_submit($conn, (int)$b, 1) === true, 'Submitted for approval');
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
    check(acg_decide($conn, (int)$b, 'communication', 'approved', 4, $H) === true, 'Independent communications approval');
    check(acg_batch($conn, (int)$b)['status'] === 'approved', 'Batch approved');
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

    // Cancel stops unsent messages.
    $conn->query("INSERT INTO applications VALUES (8,10,'Waitlisted','Eta','eta@x.org','Ed',NULL,NULL,NULL,NULL)");
    $b3 = acg_create_batch($conn, 10, 'Waitlisted', 's {name}', 'b', 1);
    check(acg_cancel($conn, (int)$b3, 1) === true && acg_dispatch($conn, (int)$b3, 5)['sent'] === 0, 'Cancelled communication never delivers');

    // Audit trail.
    $events = array_column(acg_fetch_all($conn, 'SELECT DISTINCT event FROM app_comm_audit'), 'event');
    foreach (['policy_saved', 'screening_finalized', 'batch_created', 'approval_recorded', 'batch_revised', 'release_denied', 'batch_released',
              'recipient_sent', 'recipient_failed', 'dispatch_blocked', 'recipient_reconciled', 'batch_cancelled'] as $ev) {
        check(in_array($ev, $events, true), "Audit records {$ev}");
    }
    $pii = acg_fetch_one($conn, "SELECT COUNT(*) n FROM app_comm_audit WHERE details LIKE '%@%'", '', []);
    check((int)$pii['n'] === 0, 'Audit details carry no email addresses');
}

echo "\n{$passes} passed, {$fails} failed\n";
exit($fails ? 1 : 0);
