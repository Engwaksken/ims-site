<?php
declare(strict_types=1);

/*
| Enquiries: the public form /enquiry and the staff list /enquiries. For questions that are not a
| booking or an application (space, tours, partnerships). Uses the gb_* query helpers.
| Tables: database/migrations/2026_12_23_enquiries.sql.
*/

require_once __DIR__ . '/guest-bookings.php';

const ENQ_TOPICS = [
    'space' => 'Office or desk space',
    'tour' => 'A tour of the hub',
    'partnership' => 'Partnership',
    'programme' => 'Programmes and accelerator',
    'other' => 'Something else',
];
/** Choices of the Visit us tab. They are kept as the first lines of the message. */
const ENQ_TOUR_TIMES = ['10 AM', '3 PM', 'Another time'];
const ENQ_TOUR_INTERESTS = ['Desk space', 'An office for a team', 'Meeting rooms', 'Event space', 'Programmes or training'];
/** Tabs of /enquiry: [label, icon, topic it always sends or null]. */
const ENQ_TABS = [
    'ask' => ['Ask a question', 'fa-circle-question', null],
    'visit' => ['Visit us', 'fa-person-walking', 'tour'],
    'book' => ['Book a space', 'fa-door-open', null],
    'programmes' => ['Programmes', 'fa-rocket', 'programme'],
];
/** Tabs of /enquiries: [label, icon, condition]. */
const ENQ_KINDS = [
    'all' => ['Everything', 'fa-inbox', '1 = 1'],
    'ask' => ['Questions', 'fa-circle-question', "e.topic NOT IN ('tour', 'programme')"],
    'visit' => ['Visits', 'fa-person-walking', "e.topic = 'tour'"],
    'programmes' => ['Programmes', 'fa-rocket', "e.topic = 'programme'"],
];
/** status => [label, pill class] */
const ENQ_STATUSES = [
    'New' => ['New', 'status-pending'],
    'Replied' => ['Replied', 'status-in-progress'],
    'Done' => ['Done', 'status-completed'],
    'Spam' => ['Spam', 'status-cancelled'],
];
const ENQ_ROLES = ['Administrator', 'Operations/Admin'];

require_once __DIR__ . '/enquiry-replies.php';

if (!function_exists('enq_can_manage')) {

    function enq_can_manage(): bool
    {
        return ims_allowed('enquiries.manage', ENQ_ROLES, 'Read, assign and answer every enquiry');
    }

    function enq_ready(mysqli $conn): bool
    {
        $r = $conn->query("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('enquiries', 'enquiry_messages')");
        return $r && (int)$r->fetch_assoc()['n'] === 2;
    }

    function enq_ensure_schema(mysqli $conn): bool
    {
        if (enq_ready($conn)) {
            return true;
        }
        $sql = (string)@file_get_contents(dirname(__DIR__, 2) . '/database/migrations/2026_12_23_enquiries.sql');
        foreach (array_filter(array_map('trim', explode(';', (string)preg_replace('/^--.*$/m', '', $sql)))) as $statement) {
            if (!$conn->query($statement)) {
                error_log('enquiries schema: ' . $conn->error);
                return false;
            }
        }
        return enq_ready($conn);
    }

    function enq_text($value, int $max): string
    {
        $value = is_string($value) ? str_replace("\r\n", "\n", $value) : '';
        return mb_substr(trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value)), 0, $max);
    }

    /** Checks the public form. Returns [enquiry, null] or [null, message]. */
    function enq_check(array $in): array
    {
        [$person, $error] = gb_check_person($in);
        if (!$person) {
            return [null, $error];
        }
        $topic = is_string($in['topic'] ?? null) ? $in['topic'] : '';
        if (!isset(ENQ_TOPICS[$topic])) {
            return [null, 'Please choose what your question is about.'];
        }
        $message = enq_text($in['message'] ?? '', 4000);
        if ($topic === 'tour') {
            $time = is_string($in['tour_time'] ?? null) && in_array($in['tour_time'], ENQ_TOUR_TIMES, true) ? $in['tour_time'] : '';
            if ($time === 'Another time' && mb_strlen($message) < 2) {
                return [null, 'Please write the time that suits you in the message box.'];
            }
            $interests = array_values(array_intersect(ENQ_TOUR_INTERESTS, array_filter((array)($in['interests'] ?? []), 'is_string')));
            $message = trim(($time !== '' ? "Preferred time: $time\n" : '') . ($interests ? 'Interested in: ' . implode(', ', $interests) . "\n" : '') . "\n" . $message);
            $message = $message !== '' ? $message : 'I would like to visit the hub.';
        } elseif (mb_strlen($message) < 5) {
            return [null, 'Please write your question.'];
        }
        $date = is_string($in['preferred_date'] ?? null) ? $in['preferred_date'] : '';
        if ($topic !== 'tour' || $date === '') {
            $date = null;
        } elseif (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $date < date('Y-m-d')) {
            return [null, 'Please choose a date from today on for your visit.'];
        }
        return [$person + ['topic' => $topic, 'message' => $message, 'preferred_date' => $date, 'heard_from' => gb_clean($in['heard_from'] ?? '', 150)], null];
    }

    /** Saves an enquiry and tells the person and the staff. Returns null, or a message when it failed. */
    function enq_create(mysqli $conn, array $e): ?string
    {
        $ipKey = 'enquiry-ip:' . ims_client_ip();
        $emailKey = 'enquiry:' . $e['email'];
        if (ims_rate_limit_too_many($ipKey, 10, 3600) || ims_rate_limit_too_many($emailKey, 5, 3600)) {
            return 'You have sent several questions already. Please try again in an hour.';
        }
        if (!enq_ensure_schema($conn)) {
            return 'We could not save your question. Please contact us another way.';
        }
        // The same question again (a double tap): it is already with us.
        if (gb_rows($conn, 'SELECT enquiry_id FROM enquiries WHERE email = ? AND message = ? AND created_at > ?', 'sss',
            [$e['email'], $e['message'], date('Y-m-d H:i:s', time() - 600)])) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        if (gb_run($conn, 'INSERT INTO enquiries (topic, full_name, email, phone, organisation, message, preferred_date, heard_from, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'ssssssssss',
            [$e['topic'], $e['full_name'], $e['email'], $e['phone'], $e['organisation'], $e['message'], $e['preferred_date'], $e['heard_from'], $now, $now]) < 1) {
            return 'We could not save your question. Please try again.';
        }
        $id = (int)$conn->insert_id;
        ims_rate_limit_hit($ipKey, 3600);
        ims_rate_limit_hit($emailKey, 3600);

        try {
            require_once __DIR__ . '/mail-function.php';
            $topic = ENQ_TOPICS[$e['topic']];
            $auto = null;
            $given = null;
            try {
                $auto = enr_reply_now($conn, $e['topic']);
                $given = enr_assign($conn, $id, $e['topic']);
            } catch (Throwable $x) {
                error_log('enquiries automatic reply: ' . $x->getMessage());
            }
            // Their own words are left out: the address is not checked, so this must not carry a message to a stranger.
            if ($auto !== null) {
                $sent = sendEmail($e['email'], 'We have your question (' . $id . ')', enr_email($e['full_name'], $auto), "Dear {$e['full_name']},\n\n" . enr_plain($auto)) === true;
                gb_run($conn, "INSERT INTO enquiry_messages (enquiry_id, kind, body, emailed, created_at) VALUES (?, 'auto', ?, ?, ?)", 'isis', [$id, $auto, $sent ? 1 : 0, date('Y-m-d H:i:s')]);
            } else {
                sendEmail($e['email'], 'We have your question (' . $id . ')', email_wrapper('<h3>Thank you</h3><p>Dear ' . gb_e($e['full_name']) . ',</p><p>We have your question about <strong>'
                . gb_e($topic) . '</strong> and will answer by email.</p>' . email_questions_line() . email_signoff()),
                "Thank you\n\nDear {$e['full_name']},\n\nWe have your question about $topic and will answer by email.");
            }
            $staff = gb_rows($conn, "SELECT user_id, email FROM users WHERE role IN ('" . implode("','", ENQ_ROLES) . "') AND is_active = 1");
            foreach ($staff as $s) {
                if ((int)$s['user_id'] !== (int)($given['user_id'] ?? 0)) {
                    notify_user((int)$s['user_id'], 'New enquiry', $e['full_name'] . ' asked about: ' . $topic . ($given ? '. Given to ' . $given['full_name'] . '.' : ''), 'info', $id, 'enquiry');
                }
            }
            if ($given) {
                notify_user((int)$given['user_id'], 'Enquiry for you to answer', $e['full_name'] . ' asked about: ' . $topic, 'info', $id, 'enquiry');
            }
            // The email goes to the person who has it, or to every manager when nobody does.
            $to = array_values(array_filter($given ? [$given['email']] : array_column($staff, 'email')));
            if ($to) {
                $link = email_app_url() . 'enquiries?id=' . $id;
                sendEmail($to, 'New enquiry: ' . $topic, email_wrapper('<h3>New enquiry</h3><p><strong>' . gb_e($e['full_name']) . '</strong> asked about <strong>' . gb_e($topic)
                    . "</strong>." . ($e['preferred_date'] ? ' They would like to visit on <strong>' . date('l j F Y', strtotime($e['preferred_date'])) . '</strong>.' : '') . "</p><div class='info-box'>" . nl2br(gb_e($e['message'])) . "</div><a href='" . $link . "' class='btn'>Answer in IMS</a>"),
                    "New enquiry\n{$e['full_name']} asked about $topic." . ($e['preferred_date'] ? "\nVisit on: " . date('l j F Y', strtotime($e['preferred_date'])) : '') . "\n\n{$e['message']}\n\nAnswer in IMS: $link");
            }
        } catch (Throwable $x) {
            error_log('enquiries email: ' . $x->getMessage());
        }
        return null;
    }

    function enq_get(mysqli $conn, int $id): ?array
    {
        return gb_rows($conn, 'SELECT e.*, u.full_name AS assigned_name FROM enquiries e LEFT JOIN users u ON u.user_id = e.assigned_to WHERE e.enquiry_id = ?', 'i', [$id])[0] ?? null;
    }

    /** Active staff who can be given an enquiry: [user_id => name]. */
    function enq_staff(mysqli $conn): array
    {
        require_once __DIR__ . '/hr.php';
        return array_column(hr_staff_users($conn), 'full_name', 'user_id');
    }

    /** Emails an answer and keeps it with the enquiry. Returns [ok, message]. */
    function enq_reply(mysqli $conn, array $e, string $body, int $uid, string $staffName): array
    {
        if (gb_rows($conn, "SELECT message_id FROM enquiry_messages WHERE enquiry_id = ? AND kind = 'reply' AND body = ? AND emailed = 1 AND created_at > ?", 'iss',
            [(int)$e['enquiry_id'], $body, date('Y-m-d H:i:s', time() - 120)])) {
            return [true, 'That answer was already sent.'];
        }
        require_once __DIR__ . '/mail-function.php';
        $topic = ENQ_TOPICS[$e['topic']] ?? 'your question';
        $sent = sendEmail($e['email'], 'Your question: ' . $topic, email_wrapper('<p>Dear ' . gb_e($e['full_name']) . ',</p><p>' . enr_html($body) . '</p><p>'
            . gb_e($staffName) . "</p><div class='info-box'><strong>You asked</strong><br>" . nl2br(gb_e($e['message'])) . '</div>' . email_questions_line() . email_signoff()),
            "Dear {$e['full_name']},\n\n" . enr_plain($body) . "\n\n$staffName\n\nYou asked:\n{$e['message']}") === true;
        $now = date('Y-m-d H:i:s');
        $saved = gb_run($conn, "INSERT INTO enquiry_messages (enquiry_id, kind, body, emailed, user_id, created_at) VALUES (?, 'reply', ?, ?, ?, ?)", 'isiis',
            [(int)$e['enquiry_id'], $body, $sent ? 1 : 0, $uid, $now]) > 0;
        if ($sent) {
            gb_run($conn, "UPDATE enquiries SET status = 'Replied', assigned_to = COALESCE(assigned_to, ?), updated_at = ? WHERE enquiry_id = ?", 'isi', [$uid, $now, (int)$e['enquiry_id']]);
        }
        log_action($uid, 'Enquiry Reply', 'enquiries', (int)$e['enquiry_id'], $sent ? 'Answer emailed' : 'Answer could not be emailed');
        return [$sent, $sent ? ($saved ? 'Your answer was emailed.' : 'Your answer was emailed, but could not be saved here.')
            : 'The email could not be sent. ' . ($saved ? 'Your answer is kept below, marked as not sent.' : 'Please try again.')];
    }
}
