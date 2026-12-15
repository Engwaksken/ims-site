<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Application status emails
|--------------------------------------------------------------------------
| Tells an applicant their application's outcome (Shortlisted, Waitlisted,
| Accepted or Rejected). Changing a status does NOT email anyone: staff send
| the emails from Manage Applications ("Send status emails") once the whole
| review is finished, so each applicant only hears their final status.
| application_status_emails records the status each applicant was last
| emailed about; an application is pending when its current status is an
| email status that differs from that record. Internal comments, scores and
| reviewer notes are never included.
*/

require_once __DIR__ . '/mail-function.php';

/** Statuses that email the applicant. */
const APPSTATUS_EMAIL_STATUSES = ['Shortlisted', 'Waitlisted', 'Accepted', 'Rejected'];

if (!function_exists('appstatus_fetch')) {
    /** Applicant contact details for one application, or null. */
    function appstatus_fetch(mysqli $conn, int $applicationId): ?array
    {
        $stmt = $conn->prepare("
            SELECT a.application_id, a.startup_name,
                   COALESCE(NULLIF(TRIM(a.email), ''), u.email) AS email,
                   COALESCE(NULLIF(TRIM(a.contact_person), ''), u.full_name, a.startup_name) AS contact_name,
                   o.opportunity_title
            FROM applications a
            JOIN application_opportunities o ON o.opportunity_id = a.opportunity_id
            LEFT JOIN users u ON u.user_id = a.submitted_by
            WHERE a.application_id = ?
            LIMIT 1
        ");
        if (!$stmt) {
            error_log('[application-status-emails] fetch: ' . $conn->error);
            return null;
        }
        $stmt->bind_param('i', $applicationId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();

        return $row;
    }
}

if (!function_exists('appstatus_ensure_schema')) {
    /**
     * Creates the sent-email ledger. On first creation, applications already in
     * an outcome status are recorded as UNVERIFIED (verified = 0): they may have
     * been emailed under the old behaviour, so they are never sent again
     * automatically, but there is no evidence either, so applicants do not see
     * them until staff confirm on Application Communications. A ledger created
     * before the verified column existed keeps its rows as verified (they were
     * real outcome emails).
     */
    function appstatus_ensure_schema(mysqli $conn): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            $exists = $conn->query("SHOW TABLES LIKE 'application_status_emails'");
            $isNew  = !$exists || $exists->num_rows === 0;
            $ok = (bool)$conn->query("
                CREATE TABLE IF NOT EXISTS application_status_emails (
                    application_id INT NOT NULL PRIMARY KEY,
                    status VARCHAR(50) NOT NULL,
                    sent_at DATETIME NOT NULL,
                    sent_by INT NULL,
                    verified TINYINT(1) NOT NULL DEFAULT 1
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            if ($ok && !$isNew) {
                $col = $conn->query("SHOW COLUMNS FROM application_status_emails LIKE 'verified'");
                if ($col && $col->num_rows === 0) {
                    $ok = (bool)$conn->query('ALTER TABLE application_status_emails ADD COLUMN verified TINYINT(1) NOT NULL DEFAULT 1');
                }
            }
            if ($ok && $isNew) {
                $list = "'" . implode("','", APPSTATUS_EMAIL_STATUSES) . "'";
                $conn->query("
                    INSERT IGNORE INTO application_status_emails (application_id, status, sent_at, sent_by, verified)
                    SELECT application_id, status, NOW(), NULL, 0
                    FROM applications WHERE status IN ({$list})
                ");
            }
        } catch (Throwable $e) {
            error_log('[application-status-emails] schema: ' . $e->getMessage());
            $ok = false;
        }
        return $ok;
    }
}

if (!function_exists('appstatus_pending')) {
    /**
     * Applications of one opportunity whose applicant has not been emailed
     * their current status. Optionally limited to some statuses.
     *
     * @param string[] $statuses
     * @return array<int, array{application_id:int, startup_name:string, status:string, email:string}>
     */
    function appstatus_pending(mysqli $conn, int $opportunityId, array $statuses = []): array
    {
        if (!appstatus_ensure_schema($conn)) {
            return [];
        }
        $statuses = array_values(array_intersect($statuses ?: APPSTATUS_EMAIL_STATUSES, APPSTATUS_EMAIL_STATUSES));
        if (!$statuses) {
            return [];
        }
        $in   = implode(',', array_fill(0, count($statuses), '?'));
        $stmt = $conn->prepare("
            SELECT a.application_id, a.startup_name, a.status,
                   COALESCE(NULLIF(TRIM(a.email), ''), u.email, '') AS email
            FROM applications a
            LEFT JOIN users u ON u.user_id = a.submitted_by
            LEFT JOIN application_status_emails e ON e.application_id = a.application_id
            WHERE a.opportunity_id = ?
              AND a.status IN ({$in})
              AND (e.application_id IS NULL OR e.status <> a.status)
            ORDER BY FIELD(a.status, 'Accepted', 'Shortlisted', 'Waitlisted', 'Rejected'), a.startup_name
        ");
        if (!$stmt) {
            error_log('[application-status-emails] pending: ' . $conn->error);
            return [];
        }
        $stmt->bind_param('i' . str_repeat('s', count($statuses)), $opportunityId, ...$statuses);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('appstatus_mark_sent')) {
    function appstatus_mark_sent(mysqli $conn, int $applicationId, string $status, int $userId): void
    {
        $stmt = $conn->prepare("
            INSERT INTO application_status_emails (application_id, status, sent_at, sent_by, verified)
            VALUES (?, ?, NOW(), ?, 1)
            ON DUPLICATE KEY UPDATE status = VALUES(status), sent_at = VALUES(sent_at), sent_by = VALUES(sent_by), verified = 1
        ");
        if (!$stmt) {
            error_log('[application-status-emails] mark: ' . $conn->error);
            return;
        }
        $stmt->bind_param('isi', $applicationId, $status, $userId);
        $stmt->execute();
        $stmt->close();
    }
}

if (!function_exists('appstatus_notify')) {
    /**
     * Email the applicant about their new status.
     * Returns true when sent, or an error string.
     */
    function appstatus_notify(mysqli $conn, int $applicationId, string $status): bool|string
    {
        if (!in_array($status, APPSTATUS_EMAIL_STATUSES, true)) {
            return 'No email for this status.';
        }

        $app = appstatus_fetch($conn, $applicationId);
        if (!$app) {
            return 'Application not found.';
        }

        $email = trim((string)($app['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'No valid email address on the application.';
        }

        $brand     = email_brand();
        $name      = trim((string)($app['contact_name'] ?? '')) ?: 'there';
        $startup   = trim((string)($app['startup_name'] ?? ''));
        $title     = trim((string)($app['opportunity_title'] ?? '')) ?: 'the opportunity';
        $reference = 'APP-' . str_pad((string)$applicationId, 6, '0', STR_PAD_LEFT);
        $portalUrl = email_app_url() . 'my-applications';
        $for       = email_h($title) . ($startup !== '' ? ' (' . email_h($startup) . ')' : '');

        [$subject, $heading, $body, $plain] = match ($status) {
            'Shortlisted' => [
                "You've been shortlisted: {$title}",
                'You have been shortlisted',
                "<p>Good news! Your application for <strong>{$for}</strong> has been <strong>shortlisted</strong>.
                    It has passed the first screening and will now go through a more detailed review.</p>
                 <p>This is not a final decision yet. We will contact you about the next steps, which may include
                    an interview or a request for more information. Please keep your contact details up to date.</p>",
                "Your application for {$title} has been shortlisted. It has passed the first screening and will now be reviewed in more detail. This is not a final decision yet; we will contact you about next steps.",
            ],
            'Waitlisted' => [
                "Your application is on our waiting list: {$title}",
                'You are on our waiting list',
                "<p>Thank you for applying for <strong>{$for}</strong>. Your application was strong, but we could not
                    offer a place in this round straight away, so it has been put on our <strong>waiting list</strong>.</p>
                 <p>If a place becomes available, we will contact you. You don't need to do anything for now,
                    but please keep your contact details up to date.</p>",
                "Your application for {$title} has been put on our waiting list. We could not offer a place straight away, but if one becomes available we will contact you. You don't need to do anything for now.",
            ],
            'Accepted' => [
                "Congratulations! Your application has been accepted: {$title}",
                'Your application has been accepted',
                "<p>Congratulations! We are pleased to tell you that your application for <strong>{$for}</strong>
                    has been <strong>accepted</strong>.</p>
                 <p>A member of our team will contact you soon about onboarding and what happens next.</p>",
                "Congratulations! Your application for {$title} has been accepted. A member of our team will contact you soon about onboarding and next steps.",
            ],
            'Rejected' => [
                "Update on your application: {$title}",
                'Update on your application',
                "<p>Thank you for applying for <strong>{$for}</strong> and for the time you put into your application.</p>
                 <p>After careful consideration, we are sorry to tell you that your application was
                    <strong>not successful</strong> this time. We encourage you to apply for future opportunities.</p>",
                "Thank you for applying for {$title}. After careful consideration, your application was not successful this time. We encourage you to apply for future opportunities.",
            ],
        };

        $content = "
            <h3>" . email_h($heading) . "</h3>
            <p>Hi " . email_h($name) . ",</p>
            {$body}
            <div class='info-box'>
                <div><strong>Reference:</strong> {$reference}</div>
                <div><strong>Opportunity:</strong> " . email_h($title) . "</div>
                <div><strong>Status:</strong> " . email_h($status) . "</div>
            </div>
            <a href='" . email_h($portalUrl) . "' class='btn'>View My Applications</a>
            " . email_questions_line() . '
            ' . email_signoff();

        $alt = "Hi {$name},\n\n{$plain}\n\nReference: {$reference}\nMy Applications: {$portalUrl}\n\n" . $brand['name'];

        if (!function_exists('sendEmail')) {
            return 'Mail unavailable.';
        }

        try {
            $result = sendEmail($email, $subject, email_wrapper($content, 'Application update'), $alt);
        } catch (Throwable $e) {
            error_log('[application-status-emails] send: ' . $e->getMessage());
            return 'Email could not be sent.';
        }

        return $result === true ? true : (is_string($result) && $result !== '' ? $result : 'Email could not be sent.');
    }
}
