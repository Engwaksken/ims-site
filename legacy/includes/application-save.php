<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Saving applications safely
|--------------------------------------------------------------------------
| Shared by the standard form (submit-application-process.php) and the
| custom forms (apply-form.php): answers are checked against the live
| `applications` table first, so one that does not fit is explained to the
| applicant instead of failing the whole save.
*/

/** A save problem whose message is written for the applicant. */
final class ApplicationAnswerException extends RuntimeException
{
}

/** INFORMATION_SCHEMA rows for `applications`, keyed by column name. */
function aps_columns(mysqli $conn, bool $refresh = false): array
{
    static $columns = null;
    if ($columns === null || $refresh) {
        $columns = [];
        $res = $conn->query(
            "SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH AS max_length,
                    IS_NULLABLE, COLUMN_DEFAULT, EXTRA
               FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applications'"
        );
        while ($res && ($row = $res->fetch_assoc())) {
            $columns[(string)$row['COLUMN_NAME']] = $row;
        }
    }

    return $columns;
}

/**
 * Add answer columns this database lacks, so no answer is dropped.
 * DDL commits: call before the save transaction.
 */
function aps_add_missing_columns(mysqli $conn, array $names): void
{
    $have = aps_columns($conn);
    if (!$have) {
        return;
    }
    $added = false;
    foreach ($names as $name) {
        if (isset($have[$name]) || !preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            continue;
        }
        if ($conn->query("ALTER TABLE `applications` ADD COLUMN `{$name}` " . ($name === 'cohort_id' ? 'INT' : 'TEXT') . ' NULL')) {
            $added = true;
        } else {
            error_log("applications: could not add column {$name}: " . $conn->error);
        }
    }
    if ($added) {
        aps_columns($conn, true);
    }
}

/** What to store in a NOT NULL column that has no answer; null = leave to the database. */
function aps_blank(array $column): ?string
{
    return match (strtolower((string)$column['DATA_TYPE'])) {
        'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext' => '',
        'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double' => '0',
        default => null,
    };
}

/**
 * Fit the fields to the live table.
 *
 * $copyKept: the full answers are stored elsewhere too (form_answers), so a
 * summary column may be shortened or left out. Otherwise an answer that is
 * too long throws ApplicationAnswerException naming the question.
 */
function aps_fit(mysqli $conn, array $fields, bool $isInsert, bool $copyKept, array $labels = []): array
{
    $columns = aps_columns($conn);
    if (!$columns) {
        return $fields;
    }

    foreach ($fields as $name => $value) {
        $column = $columns[$name] ?? null;
        if (!$column) {
            if ($copyKept && !in_array($name, ['form_answers', 'status', 'opportunity_id'], true)) {
                unset($fields[$name]);
            }
            continue;
        }

        if ($value === null) {
            if ($column['IS_NULLABLE'] === 'NO' && ($blank = aps_blank($column)) !== null) {
                $fields[$name] = $blank;
            }
            continue;
        }

        $text = (string)$value;
        $type = strtolower((string)$column['DATA_TYPE']);
        $max = (int)$column['max_length'];
        // CHARACTER_MAXIMUM_LENGTH counts characters for (VAR)CHAR, bytes for TEXT.
        $length = in_array($type, ['char', 'varchar'], true) ? mb_strlen($text, 'UTF-8') : strlen($text);

        if ($max > 0 && $type !== 'enum' && $type !== 'set' && $length > $max) {
            if (!$copyKept) {
                $label = $labels[$name] ?? ucfirst(str_replace('_', ' ', $name));
                throw new ApplicationAnswerException(
                    "Your answer for \"{$label}\" is too long. Please shorten it to {$max} characters or fewer and submit again."
                );
            }
            $fields[$name] = in_array($type, ['char', 'varchar'], true) ? mb_substr($text, 0, $max, 'UTF-8') : mb_strcut($text, 0, $max, 'UTF-8');
        } elseif ($copyKept && $type === 'enum' && $name !== 'status'
            && preg_match_all("/'((?:[^']|'')*)'/", (string)$column['COLUMN_TYPE'], $options)) {
            // "female " or "Prefer not to say" in a Male/Female list.
            $match = null;
            foreach ($options[1] as $option) {
                $option = str_replace("''", "'", $option);
                if (strcasecmp($option, trim($text)) === 0) {
                    $match = $option;
                }
            }
            if ($match !== null) {
                $fields[$name] = $match;
            } else {
                unset($fields[$name]);
            }
        }
    }

    if ($isInsert) {
        foreach ($columns as $name => $column) {
            if (!array_key_exists($name, $fields) && $column['IS_NULLABLE'] === 'NO' && $column['COLUMN_DEFAULT'] === null
                && !str_contains(strtolower((string)$column['EXTRA']), 'auto_increment')
                && ($blank = aps_blank($column)) !== null) {
                $fields[$name] = $blank;
            }
        }
    }

    return $fields;
}

/** Update a submitted application. Fields must already have been through aps_fit(). */
function aps_update_submitted(mysqli $conn, int $applicationId, array $fields): void
{
    if (!$fields) {
        return;
    }
    $set = implode(', ', array_map(static fn(string $name): string => "`{$name}` = ?", array_keys($fields)));
    $values = array_map(static fn(mixed $v): ?string => $v === null ? null : (string)$v, array_values($fields));
    $values[] = (string)$applicationId;
    $stmt = $conn->prepare("UPDATE applications SET {$set} WHERE application_id = ? AND status <> 'Draft' LIMIT 1");
    if (!$stmt || !$stmt->bind_param(str_repeat('s', count($values)), ...$values) || !$stmt->execute()) {
        throw new RuntimeException('application update: ' . ($stmt ? ims_db_error($stmt->error) : ims_db_error($conn->error)));
    }
    $stmt->close();
}

/**
 * Remove an applicant account made by this request when its application was
 * not saved. Otherwise their next try is refused with "account already
 * exists", for an account whose password they were never given.
 */
function aps_remove_new_account(mysqli $conn, int $userId): void
{
    if ($userId < 1) {
        return;
    }
    try {
        $stmt = $conn->prepare(
            "DELETE FROM users WHERE user_id = ? AND role = 'Applicant'
                AND NOT EXISTS (SELECT 1 FROM applications a WHERE a.submitted_by = ?) LIMIT 1"
        );
        if (!$stmt || !$stmt->bind_param('ii', $userId, $userId) || !$stmt->execute()) {
            error_log('application account clean-up: ' . ($stmt ? $stmt->error : $conn->error));
        }
    } catch (Throwable $e) {
        error_log('application account clean-up: ' . $e->getMessage());
    }
}

/**
 * Send the browser to $url now and keep running, so a slow or unreachable
 * mail server cannot turn a saved application into a timeout error.
 * Session values must be set before this; the session is closed here.
 */
function aps_redirect_then_continue(string $url): void
{
    ignore_user_abort(true);
    header('Location: ' . $url, true, 303);
    session_write_close();

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        while (ob_get_level() > 0 && @ob_end_clean()) {
            // Nothing to show: the body is empty.
        }
        header('Content-Length: 0');
        header('Connection: close');
        flush();
    }
}
