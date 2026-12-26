<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| QuickBooks Online: approved payment vouchers -> unpaid bills (one way)
|--------------------------------------------------------------------------
|   Administrator   connects the company under Settings > QuickBooks
|   Finance         matches budget categories to accounts and sends vouchers
|                   on the QuickBooks page (quickbooks.php)
|
| QuickBooks holds the accounts. The IMS only ever adds bills and suppliers
| there: it never pays, changes or deletes anything.
|
| A voucher must not become two bills, so before one is created:
|   - QuickBooks is asked for a bill with the voucher's number. One made by the
|     IMS for this voucher is linked; any other stops the voucher.
|   - the request has an ID that is kept when no answer came back, and
|     QuickBooks answers a repeated ID with the first result.
|   - one lock covers all sending, and the renewal of the access keys, because
|     each renewal replaces the previous key.
|
| Everything is stored per QuickBooks company (realm).
*/

require_once __DIR__ . '/backup-service.php';   // backup_setting(), backup_setting_save()
require_once __DIR__ . '/budget-lines.php';

const QBO_FINANCE_ROLES = ['Administrator', 'Finance', 'Accountant'];
const QBO_TRACKING = ['none' => 'Do not track projects', 'class' => 'Class', 'customer' => 'Customer / project'];
/** Account types a bill line cannot or should not be charged to. */
const QBO_EXCLUDED_ACCOUNTS = ['Accounts Payable', 'Accounts Receivable', 'Bank', 'Credit Card', 'Income', 'Other Income'];

/** An answer (or no answer) from QuickBooks. $code = HTTP status, 0 = none. */
final class QboError extends RuntimeException
{
    public string $fault = '';

    public static function make(string $message, int $status, string $fault = ''): self
    {
        $error = new self($message, $status);
        $error->fault = $fault;
        return $error;
    }

    /** The request may have been carried out although no usable answer came back. */
    public function unsure(): bool
    {
        return $this->getCode() === 0 || $this->getCode() >= 500;
    }

    /** The other vouchers would fail the same way (sign-in, access, limits, offline). */
    public function affectsAll(): bool
    {
        return $this->unsure() || in_array($this->getCode(), [401, 403, 429], true);
    }
}

function qbo_can_use(): bool
{
    return ims_allowed('vouchers.quickbooks', QBO_FINANCE_ROLES, 'Match accounts and send approved vouchers to QuickBooks');
}

function qbo_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $end = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    foreach ([
        "CREATE TABLE IF NOT EXISTS qbo_refs (realm_id VARCHAR(30) NOT NULL, kind VARCHAR(10) NOT NULL, qbo_id VARCHAR(30) NOT NULL,
            name VARCHAR(500) NOT NULL, detail VARCHAR(100) NULL, PRIMARY KEY (realm_id, kind, qbo_id) $end",
        "CREATE TABLE IF NOT EXISTS qbo_matches (realm_id VARCHAR(30) NOT NULL, kind VARCHAR(10) NOT NULL, local_key VARCHAR(150) NOT NULL,
            qbo_id VARCHAR(30) NOT NULL, updated_by INT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (realm_id, kind, local_key) $end",
        "CREATE TABLE IF NOT EXISTS qbo_vouchers (realm_id VARCHAR(30) NOT NULL, voucher_id INT NOT NULL, status VARCHAR(10) NOT NULL, qbo_id VARCHAR(30) NULL,
            request_id VARCHAR(50) NOT NULL, content_hash CHAR(40) NOT NULL, error VARCHAR(500) NULL, sent_by INT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (realm_id, voucher_id), KEY idx_qbo_voucher (voucher_id) $end",
    ] as $sql) {
        if (!$conn->query($sql)) {
            error_log('[quickbooks] schema: ' . $conn->error);
            return $ready = false;
        }
    }
    return $ready = true;
}

/** Runs a prepared statement; rows for a SELECT, else []. */
function qbo_sql(mysqli $conn, string $sql, string $types = '', mixed ...$values): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt || ($types !== '' && !$stmt->bind_param($types, ...$values)) || !$stmt->execute()) {
        throw new RuntimeException('QuickBooks records could not be read or saved: ' . ims_db_error($conn->error));
    }
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

/** One at a time: sending, reading lists and renewing keys. */
function qbo_locked(mysqli $conn, callable $work): mixed
{
    $lock = $conn->query("SELECT GET_LOCK('ims_quickbooks', 15)");
    if (!$lock || (int)($lock->fetch_row()[0] ?? 0) !== 1) {
        throw new RuntimeException('QuickBooks is busy with another request from the IMS. Try again in a minute.');
    }
    try {
        return $work();
    } finally {
        $conn->query("SELECT RELEASE_LOCK('ims_quickbooks')");
    }
}

/*
|--------------------------------------------------------------------------
| Connection
|--------------------------------------------------------------------------
*/
function qbo_setting(mysqli $conn, string $key, string $default = ''): string
{
    return backup_setting($conn, 'qbo_' . $key, $default);
}

function qbo_save(mysqli $conn, array $values, int $userId = 0): void
{
    foreach ($values as $key => $value) {
        backup_setting_save($conn, 'qbo_' . $key, (string)$value, $userId);
    }
}

function qbo_redirect_uri(): string
{
    return rtrim((string)APP_URL, '/') . '/quickbooks-callback';
}

/** The connected company, or '' when there is none. */
function qbo_realm(mysqli $conn): string
{
    return qbo_setting($conn, 'refresh_token') !== '' ? qbo_setting($conn, 'realm_id') : '';
}

function qbo_auth_url(mysqli $conn): string
{
    $clientId = qbo_setting($conn, 'client_id');
    if ($clientId === '' || qbo_setting($conn, 'client_secret') === '') {
        throw new RuntimeException('Save the Client ID and Client Secret first.');
    }
    $state = bin2hex(random_bytes(24));
    $_SESSION['qbo_oauth_state'] = ['value' => $state, 'at' => time()];

    return 'https://appcenter.intuit.com/connect/oauth2?' . http_build_query([
        'client_id' => $clientId,
        'response_type' => 'code',
        'scope' => 'com.intuit.quickbooks.accounting',
        'redirect_uri' => qbo_redirect_uri(),
        'state' => $state,
    ]);
}

/** @return array{status:int,body:array,raw:string,error:string,tid:string} */
function qbo_http(string $method, string $url, array $headers, ?string $body = null): array
{
    $tid = '';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$tid): int {
            if (stripos($line, 'intuit_tid:') === 0) {
                $tid = trim(substr($line, 11));
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($curl);
    $status = $raw === false ? 0 : (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    $decoded = json_decode((string)$raw, true);

    return ['status' => $status, 'body' => is_array($decoded) ? $decoded : [], 'raw' => (string)$raw, 'error' => $error, 'tid' => $tid];
}

/** Asks Intuit for access keys ($grant = first connection or renewal) and stores them. */
function qbo_token_request(mysqli $conn, array $grant, int $userId = 0): string
{
    $url = defined('QBO_TOKEN_URL') ? (string)QBO_TOKEN_URL : 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';
    $res = qbo_http('POST', $url, [
        'Authorization: Basic ' . base64_encode(qbo_setting($conn, 'client_id') . ':' . qbo_setting($conn, 'client_secret')),
        'Content-Type: application/x-www-form-urlencoded',
    ], http_build_query($grant));

    $access = (string)($res['body']['access_token'] ?? '');
    $refresh = (string)($res['body']['refresh_token'] ?? '');
    if ($res['status'] !== 200 || $access === '' || $refresh === '') {
        $reason = (string)($res['body']['error'] ?? '');
        error_log('[quickbooks] keys refused: HTTP ' . $res['status'] . ' ' . $reason . ' ' . $res['error'] . ' tid ' . $res['tid']);
        if ($reason === 'invalid_grant') {
            // Access was withdrawn or ran out: only a new connection helps.
            qbo_save($conn, ['access_token' => '', 'refresh_token' => '', 'problem' => 'QuickBooks no longer accepts the saved connection. An administrator must connect again under Settings > QuickBooks.'], $userId);
            throw QboError::make('QuickBooks no longer accepts the saved connection. Ask an administrator to connect again under Settings > QuickBooks.', 401);
        }
        throw QboError::make($reason === 'invalid_client' ? 'QuickBooks refused the Client ID or Client Secret.' : 'QuickBooks sign-in did not answer. Try again in a few minutes.', $res['status'] >= 400 && $res['status'] < 500 ? 401 : 503);
    }
    // The renewal key first: the one just used no longer counts.
    qbo_save($conn, [
        'refresh_token' => $refresh,
        'access_token' => $access,
        'access_expires' => time() + max(60, (int)($res['body']['expires_in'] ?? 3600)),
        'refresh_expires' => time() + max(3600, (int)($res['body']['x_refresh_token_expires_in'] ?? 8640000)),
        'problem' => '',
    ], $userId);

    return $access;
}

function qbo_access_token(mysqli $conn, bool $renew = false): string
{
    $token = qbo_setting($conn, 'access_token');
    if (!$renew && $token !== '' && (int)qbo_setting($conn, 'access_expires', '0') > time() + 300) {
        return $token;
    }
    $refresh = qbo_setting($conn, 'refresh_token');
    if ($refresh === '') {
        throw QboError::make('QuickBooks is not connected. An administrator connects it under Settings > QuickBooks.', 401);
    }

    return qbo_token_request($conn, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
}

/** One request to the connected company. Call it inside qbo_locked(). */
function qbo_api(mysqli $conn, string $method, string $path, array $query = [], ?array $json = null): array
{
    $base = defined('QBO_API_BASE') ? (string)QBO_API_BASE
        : (qbo_setting($conn, 'environment', 'sandbox') === 'production' ? 'https://quickbooks.api.intuit.com' : 'https://sandbox-quickbooks.api.intuit.com');
    $url = $base . '/v3/company/' . rawurlencode(qbo_setting($conn, 'realm_id')) . '/' . $path . '?' . http_build_query($query + ['minorversion' => 75], '', '&', PHP_QUERY_RFC3986);
    $body = $json !== null ? json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) : null;

    for ($try = 1; ; $try++) {
        $res = qbo_http($method, $url, array_merge(['Authorization: Bearer ' . qbo_access_token($conn, $try > 1)], $body !== null ? ['Content-Type: application/json'] : []), $body);
        if ($res['status'] === 401 && $try === 1) {
            continue;   // the key ran out early: renew it once
        }
        break;
    }
    $fault = $res['body']['Fault'] ?? $res['body']['fault'] ?? null;
    if ($res['status'] >= 200 && $res['status'] < 300 && !$fault && $res['body']) {
        return $res['body'];
    }

    $first = $fault['Error'][0] ?? $fault['error'][0] ?? [];
    $code = (string)($first['code'] ?? '');
    $text = trim((string)($first['Detail'] ?? $first['detail'] ?? '')) ?: trim((string)($first['Message'] ?? $first['message'] ?? ''));
    error_log('[quickbooks] ' . $method . ' ' . $path . ': HTTP ' . $res['status'] . ' ' . $code . ' ' . $text . ' ' . $res['error'] . ' tid ' . $res['tid']);
    // A 200 without a readable answer is as uncertain as no answer.
    $status = $res['status'] >= 200 && $res['status'] < 300 ? ($fault ? 400 : 0) : $res['status'];
    throw QboError::make(match (true) {
        $status === 0 || $status >= 500 => 'QuickBooks did not answer.',
        $status === 429 => 'QuickBooks is limiting requests. Try again in a minute.',
        $status === 401 => 'QuickBooks refused the connection. An administrator may need to connect again.',
        $status === 403 => 'QuickBooks does not allow this. Check the subscription and the user who connected it.',
        default => 'QuickBooks: ' . ($text !== '' ? mb_substr($text, 0, 350) : 'the request was refused (HTTP ' . $status . ')'),
    }, $status, $code);
}

/** Text inside a QuickBooks query. */
function qbo_quote(string $text): string
{
    return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $text) . "'";
}

/** All rows of a query; $entity = the table name in the answer. */
function qbo_query(mysqli $conn, string $entity, string $where = '', string $fields = '*'): array
{
    $rows = [];
    for ($start = 1; $start <= 20001; $start += 1000) {
        $page = qbo_api($conn, 'GET', 'query', ['query' => "select $fields from $entity" . ($where !== '' ? " where $where" : '') . " startposition $start maxresults 1000"]);
        $found = $page['QueryResponse'][$entity] ?? [];
        array_push($rows, ...$found);
        if (count($found) < 1000) {
            break;
        }
    }
    return $rows;
}

/** After the administrator approved access at Intuit. Returns the company name. */
function qbo_connect(mysqli $conn, string $code, string $realm, int $userId): string
{
    if (!qbo_ensure_schema($conn)) {
        throw new RuntimeException('The QuickBooks tables could not be created. Run database/migrations/2026_12_24_quickbooks.sql.');
    }
    return qbo_locked($conn, static function () use ($conn, $code, $realm, $userId): string {
        qbo_token_request($conn, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => qbo_redirect_uri()], $userId);
        $new = qbo_setting($conn, 'realm_id') !== $realm;
        qbo_save($conn, ['realm_id' => $realm, 'connected_at' => date('Y-m-d H:i:s')] + ($new ? ['company_name' => ''] : []), $userId);
        if ($new || qbo_setting($conn, 'start_date') === '') {
            qbo_save($conn, ['start_date' => date('Y-m-d')], $userId);   // older vouchers may already be in the books
        }
        qbo_read_company($conn, $userId);
        return qbo_setting($conn, 'company_name');
    });
}

/** Name, currencies and lists of the company. Inside qbo_locked(). */
function qbo_read_company(mysqli $conn, int $userId): void
{
    $realm = qbo_setting($conn, 'realm_id');
    $info = qbo_api($conn, 'GET', 'companyinfo/' . rawurlencode($realm))['CompanyInfo'] ?? [];
    $prefs = qbo_api($conn, 'GET', 'preferences')['Preferences'] ?? [];
    $home = (string)($prefs['CurrencyPrefs']['HomeCurrency']['value'] ?? '');
    if ($home === '') {
        throw new RuntimeException('QuickBooks did not say which home currency the company uses.');
    }

    $lists = ['account' => [], 'class' => [], 'customer' => [], 'vendor' => []];
    foreach (qbo_query($conn, 'Account') as $row) {
        if (!in_array($row['AccountType'] ?? '', QBO_EXCLUDED_ACCOUNTS, true)) {
            $lists['account'][] = [$row['Id'], trim(($row['AcctNum'] ?? '') . ' ' . ($row['FullyQualifiedName'] ?? $row['Name'])), $row['AccountType'] ?? ''];
        }
    }
    $tracking = qbo_setting($conn, 'tracking', 'none');
    if ($tracking === 'class' || $tracking === 'customer') {
        foreach (qbo_query($conn, $tracking === 'class' ? 'Class' : 'Customer') as $row) {
            $lists[$tracking][] = [$row['Id'], $row['FullyQualifiedName'] ?? $row['DisplayName'] ?? $row['Name'] ?? '', ''];
        }
    }
    foreach (qbo_query($conn, 'Vendor') as $row) {
        $lists['vendor'][] = [$row['Id'], $row['DisplayName'] ?? '', $row['CurrencyRef']['value'] ?? $home];
    }

    $conn->begin_transaction();
    try {
        qbo_sql($conn, 'DELETE FROM qbo_refs WHERE realm_id = ?', 's', $realm);
        foreach ($lists as $kind => $rows) {
            foreach ($rows as [$id, $name, $detail]) {
                qbo_sql($conn, 'INSERT INTO qbo_refs (realm_id, kind, qbo_id, name, detail) VALUES (?, ?, ?, ?, ?)', 'sssss', $realm, $kind, (string)$id, mb_substr((string)$name, 0, 500), (string)$detail);
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    qbo_save($conn, [
        'company_name' => $info['CompanyName'] ?? 'QuickBooks company',
        'home_currency' => $home,
        'multicurrency' => !empty($prefs['CurrencyPrefs']['MultiCurrencyEnabled']) ? '1' : '0',
        'lists_read_at' => date('Y-m-d H:i:s'),
    ], $userId);
}

/** Withdraws access at Intuit and forgets the keys. What was sent stays recorded. */
function qbo_disconnect(mysqli $conn, int $userId): bool
{
    return qbo_locked($conn, static function () use ($conn, $userId): bool {
        $refresh = qbo_setting($conn, 'refresh_token');
        $url = defined('QBO_REVOKE_URL') ? (string)QBO_REVOKE_URL : 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke';
        $revoked = $refresh === '' || qbo_http('POST', $url, [
            'Authorization: Basic ' . base64_encode(qbo_setting($conn, 'client_id') . ':' . qbo_setting($conn, 'client_secret')),
            'Content-Type: application/json',
        ], json_encode(['token' => $refresh]))['status'] === 200;
        qbo_save($conn, ['access_token' => '', 'refresh_token' => '', 'access_expires' => '0', 'refresh_expires' => '0', 'problem' => ''], $userId);
        return $revoked;
    });
}

/*
|--------------------------------------------------------------------------
| Matching
|--------------------------------------------------------------------------
*/
/** @return array<string,array{name:string,detail:string}> QuickBooks ID => item */
function qbo_refs(mysqli $conn, string $kind): array
{
    return array_column(qbo_sql($conn, 'SELECT qbo_id, name, detail FROM qbo_refs WHERE realm_id = ? AND kind = ? ORDER BY name', 'ss', qbo_setting($conn, 'realm_id'), $kind), null, 'qbo_id');
}

/** @return array<string,array<string,string>> kind => local key => QuickBooks ID */
function qbo_matches(mysqli $conn): array
{
    $out = ['category' => [], 'line' => [], 'other' => [], 'entity' => [], 'vendor' => []];
    foreach (qbo_sql($conn, 'SELECT kind, local_key, qbo_id FROM qbo_matches WHERE realm_id = ?', 's', qbo_setting($conn, 'realm_id')) as $row) {
        $out[$row['kind']][$row['local_key']] = $row['qbo_id'];
    }
    return $out;
}

/** Saves a match; an empty $qboId removes it. */
function qbo_set_match(mysqli $conn, string $kind, string $key, string $qboId, int $userId): void
{
    $realm = qbo_setting($conn, 'realm_id');
    if ($qboId === '') {
        qbo_sql($conn, 'DELETE FROM qbo_matches WHERE realm_id = ? AND kind = ? AND local_key = ?', 'sss', $realm, $kind, $key);
        return;
    }
    $list = match ($kind) {
        'vendor' => 'vendor',
        'entity' => qbo_setting($conn, 'tracking', 'none'),
        default => 'account',
    };
    if (!qbo_sql($conn, 'SELECT 1 FROM qbo_refs WHERE realm_id = ? AND kind = ? AND qbo_id = ?', 'sss', $realm, $list, $qboId)) {
        throw new InvalidArgumentException('That is not in the lists read from QuickBooks. Refresh the lists and choose again.');
    }
    qbo_sql($conn, 'REPLACE INTO qbo_matches (realm_id, kind, local_key, qbo_id, updated_by) VALUES (?, ?, ?, ?, ?)', 'ssssi', $realm, $kind, $key, $qboId, $userId);
}

/** A supplier has one currency in QuickBooks, so each name and currency is matched on its own. */
function qbo_vendor_key(string $supplier, string $currency): string
{
    return mb_substr(mb_strtolower(qbo_supplier_name($supplier)), 0, 140) . '|' . strtoupper($currency);
}

/** Supplier name as QuickBooks accepts it (no colon, tab or new line). */
function qbo_supplier_name(string $supplier): string
{
    return mb_substr(trim((string)preg_replace('/[\s:]+/u', ' ', mb_scrub($supplier, 'UTF-8'))), 0, 90);
}

/**
 * Everything needed to turn vouchers into bills, read once for a list of them.
 */
function qbo_context(mysqli $conn): array
{
    $refs = [];
    foreach (['account', 'class', 'customer', 'vendor'] as $kind) {
        $refs[$kind] = qbo_refs($conn, $kind);
    }
    $vendors = [];
    foreach ($refs['vendor'] as $id => $vendor) {
        $vendors[qbo_vendor_key($vendor['name'], (string)$vendor['detail'])] = (string)$id;
    }
    $bva = bva_compute($conn);
    $lines = $references = [];
    foreach ($bva['lines'] as $id => $line) {
        if ((string)$line['budget_code'] !== '') {
            $lines[bva_clean_code($line['budget_code'])] = $id;
        }
    }
    foreach (array_merge($bva['orders'], $bva['notes']) as $commitment) {
        $references[mb_strtoupper(trim($commitment['reference']))] = $commitment['line_id'];
    }
    $entities = [];
    foreach (['Project' => 'SELECT project_id AS id, project_code AS code, project_name AS name FROM projects', 'Program' => 'SELECT id, program_code AS code, program_name AS name FROM programs'] as $type => $sql) {
        foreach (qbo_sql($conn, $sql) as $row) {
            $entities[$type . '-' . $row['id']] = ['code' => (string)$row['code'], 'name' => (string)$row['name']];
        }
    }
    return ['refs' => $refs, 'matches' => qbo_matches($conn), 'vendors' => $vendors, 'budget' => $bva['lines'], 'codes' => $lines, 'references' => $references, 'entities' => $entities,
        'home' => qbo_setting($conn, 'home_currency'), 'multicurrency' => qbo_setting($conn, 'multicurrency') === '1', 'tracking' => qbo_setting($conn, 'tracking', 'none'), 'rate' => ims_usd_ugx_rate($conn)];
}

/**
 * How one voucher would be sent.
 * @return array{lines:list<array>,problems:list<string>,vendor_id:string,rate:?float,total:float}
 */
function qbo_plan(array $voucher, array $ctx): array
{
    $problems = [];
    $lines = [];
    $total = 0.0;
    $currency = strtoupper((string)$voucher['currency']);
    foreach ((array)json_decode((string)$voucher['items_json'], true) as $item) {
        $amount = is_array($item) ? round((float)($item['total_price'] ?? 0), 2) : 0.0;
        if ($amount == 0.0) {
            continue;
        }
        $total += $amount;
        $code = bva_clean_code((string)($item['budget_line'] ?? ''));
        $lineId = $ctx['codes'][$code] ?? $ctx['references'][mb_strtoupper(trim((string)($item['commitment'] ?? '')))] ?? 0;
        $budget = $ctx['budget'][$lineId] ?? null;
        $code = $budget && (string)$budget['budget_code'] !== '' ? bva_clean_code($budget['budget_code']) : $code;
        $letter = bva_code_parts($code)[1] ?? '';

        $account = $ctx['matches']['line'][$code] ?? $ctx['matches']['category'][$letter] ?? $ctx['matches']['other']['*'] ?? '';
        if (!isset($ctx['refs']['account'][$account])) {
            $problems[] = $letter !== '' ? 'Match budget category ' . $letter . ' to an account' : 'Match "Items without a budget code" to an account';
            $account = '';
        }

        // Project or program: from the budget line, else the voucher's project code.
        $entity = $budget ? $budget['entity_type'] . '-' . $budget['entity_id'] : '';
        if ($entity === '' && trim((string)$voucher['project_code']) !== '') {
            foreach ($ctx['entities'] as $key => $row) {
                if (strcasecmp($row['code'], trim((string)$voucher['project_code'])) === 0) {
                    $entity = $key;
                    break;
                }
            }
        }
        $track = '';
        if ($ctx['tracking'] !== 'none' && $entity !== '') {
            $track = $ctx['matches']['entity'][$entity] ?? '';
            if (!isset($ctx['refs'][$ctx['tracking']][$track])) {
                $problems[] = 'Match ' . ($ctx['entities'][$entity]['name'] ?? $entity) . ' to a ' . strtolower(QBO_TRACKING[$ctx['tracking']]);
                $track = '';
            }
        }
        $lines[] = ['amount' => $amount, 'text' => trim(($code !== '' ? $code . ' ' : '') . ($item['item'] ?? '')), 'account' => $account, 'track' => $track];
    }
    $total = round($total, 2);
    if ($total <= 0) {
        $problems[] = 'The voucher has no amount';
    } elseif (abs($total - (float)$voucher['total_amount']) >= 0.01) {
        $problems[] = 'The items do not add up to the voucher total';
    }

    // Home currency units for one unit of the voucher's currency.
    $rate = null;
    if ($currency !== $ctx['home']) {
        if (!$ctx['multicurrency']) {
            $problems[] = 'The voucher is in ' . $currency . ' but multicurrency is off in QuickBooks (home currency ' . $ctx['home'] . ')';
        } else {
            $rate = bva_voucher_amount(1.0, $voucher, $ctx['home'], $ctx['rate']);
            if ($rate === null) {
                $problems[] = 'There is no exchange rate from ' . $currency . ' to ' . $ctx['home'] . ' in the IMS. Enter this voucher in QuickBooks by hand';
            }
        }
    }

    $key = qbo_vendor_key((string)$voucher['supplier'], $currency);
    $vendor = $ctx['matches']['vendor'][$key] ?? $ctx['vendors'][$key] ?? '';
    if ($vendor !== '' && ($ctx['refs']['vendor'][$vendor]['detail'] ?? $currency) !== $currency) {
        $problems[] = 'The matched supplier uses another currency in QuickBooks';
    }
    return ['lines' => $lines, 'problems' => array_values(array_unique($problems)), 'vendor_id' => (string)$vendor, 'rate' => $rate, 'total' => $total];
}

/*
|--------------------------------------------------------------------------
| Sending
|--------------------------------------------------------------------------
*/
/** Changes when anything sent to QuickBooks changes. */
function qbo_voucher_hash(array $voucher): string
{
    return sha1(json_encode([$voucher['voucher_no'], $voucher['voucher_date'], $voucher['supplier'], strtoupper((string)$voucher['currency']),
        round((float)$voucher['total_amount'], 2), (string)$voucher['items_json']], JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Put in the bill's memo: how the IMS recognises its own bills. */
function qbo_marker(int $voucherId): string
{
    return 'IMS voucher ID ' . $voucherId . '.';
}

/** Bill number: QuickBooks allows 21 characters. The end of a long number is what tells vouchers apart. */
function qbo_doc_number(string $voucherNo): string
{
    $voucherNo = trim($voucherNo);
    return mb_strlen($voucherNo) > 21 ? mb_substr($voucherNo, -21) : $voucherNo;
}

/** QuickBooks supplier for a voucher, added when it does not exist. */
function qbo_find_vendor(mysqli $conn, string $supplier, string $currency, string $home): string
{
    $name = qbo_supplier_name($supplier);
    if ($name === '') {
        throw new RuntimeException('The voucher has no supplier name.');
    }
    // The same supplier in a second currency is a second record, e.g. "ABC Ltd (USD)".
    $names = $currency === $home ? [$name] : [$name, $name . ' (' . $currency . ')'];
    foreach ($names as $try) {
        $found = qbo_query($conn, 'Vendor', 'DisplayName = ' . qbo_quote($try))[0] ?? null;
        if (!$found) {
            $free ??= $try;
        } elseif (($found['CurrencyRef']['value'] ?? $home) === $currency) {
            return (string)$found['Id'];
        }
    }
    if (!isset($free)) {
        $free = $name . ' (' . $currency . ')';
    }
    try {
        $new = qbo_api($conn, 'POST', 'vendor', ['requestid' => 'imss' . substr(sha1($free . '|' . $currency . '|' . date('Y-m-d')), 0, 32)],
            ['DisplayName' => $free, 'CompanyName' => $name, 'PrintOnCheckName' => $name] + (qbo_setting($conn, 'multicurrency') === '1' ? ['CurrencyRef' => ['value' => $currency]] : []))['Vendor'] ?? [];
    } catch (QboError $e) {
        if ($e->fault === '6240') {
            throw QboError::make('"' . $free . '" is already used in QuickBooks by a customer, an employee, an inactive supplier or one in another currency. Match this supplier by hand.', 400, '6240');
        }
        throw $e;
    }
    if (empty($new['Id'])) {
        throw QboError::make('QuickBooks did not confirm the new supplier.', 0);
    }
    $id = (string)$new['Id'];
    qbo_sql($conn, 'REPLACE INTO qbo_refs (realm_id, kind, qbo_id, name, detail) VALUES (?, ?, ?, ?, ?)', 'sssss', qbo_setting($conn, 'realm_id'), 'vendor', $id, $free, $currency);
    return $id;
}

function qbo_record(mysqli $conn, int $voucherId, string $status, ?string $qboId, string $requestId, string $hash, ?string $error, int $userId): void
{
    qbo_sql($conn, 'REPLACE INTO qbo_vouchers (realm_id, voucher_id, status, qbo_id, request_id, content_hash, error, sent_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', 'sisssssi',
        qbo_setting($conn, 'realm_id'), $voucherId, $status, $qboId, $requestId, $hash, $error !== null ? mb_substr($error, 0, 490) : null, $userId);
}

/** Sends one voucher. Inside qbo_locked(). Returns 'sent' or 'linked' (its bill was already there). */
function qbo_send_voucher(mysqli $conn, int $voucherId, array $ctx, int $userId): string
{
    $voucher = qbo_sql($conn, 'SELECT id, voucher_no, voucher_date, supplier, currency, exchange_rate, total_amount, project_code, items_json, approval_status FROM payment_vouchers WHERE id = ?', 'i', $voucherId)[0] ?? null;
    if (!$voucher || $voucher['approval_status'] !== 'Approved') {
        throw new RuntimeException('Only approved vouchers are sent.');
    }
    if ((string)$voucher['voucher_date'] < qbo_setting($conn, 'start_date')) {
        throw new RuntimeException('The voucher is from before the start date.');
    }
    $previous = qbo_sql($conn, 'SELECT * FROM qbo_vouchers WHERE realm_id = ? AND voucher_id = ?', 'si', qbo_setting($conn, 'realm_id'), $voucherId)[0] ?? null;
    if ($previous && $previous['status'] === 'Sent') {
        throw new RuntimeException('Already sent.');
    }
    $plan = qbo_plan($voucher, $ctx);
    if ($plan['problems']) {
        throw new RuntimeException(implode('. ', $plan['problems']) . '.');
    }

    $hash = qbo_voucher_hash($voucher);
    // Same request ID only while it is unknown whether the last try worked, and nothing changed since.
    $requestId = $previous && $previous['status'] === 'Unsure' && $previous['content_hash'] === $hash ? $previous['request_id'] : 'imsb' . bin2hex(random_bytes(16));
    $number = qbo_doc_number((string)$voucher['voucher_no']);
    $currency = strtoupper((string)$voucher['currency']);
    $looked = false;   // has QuickBooks said whether the bill is there?
    try {
        foreach (qbo_query($conn, 'Bill', 'DocNumber = ' . qbo_quote($number)) as $bill) {
            if (!str_contains((string)($bill['PrivateNote'] ?? ''), qbo_marker($voucherId))) {
                throw QboError::make('QuickBooks already has a bill numbered ' . $number . ' that was not sent from this voucher. Check it there first.', 409);
            }
            if (abs((float)($bill['TotalAmt'] ?? 0) - $plan['total']) >= 0.01) {
                throw QboError::make('QuickBooks already has the bill of this voucher, with another amount. Correct or delete it there first.', 409, 'differs');
            }
            qbo_record($conn, $voucherId, 'Sent', (string)$bill['Id'], $requestId, $hash, null, $userId);
            return 'linked';
        }
        $looked = true;

        $vendorId = $plan['vendor_id'] !== '' ? $plan['vendor_id'] : qbo_find_vendor($conn, (string)$voucher['supplier'], $currency, $ctx['home']);
        $body = [
            'VendorRef' => ['value' => $vendorId],
            'DocNumber' => $number,
            'TxnDate' => substr((string)$voucher['voucher_date'], 0, 10),
            'GlobalTaxCalculation' => 'NotApplicable',   // voucher amounts are what is paid, tax included
            'PrivateNote' => 'Payment voucher ' . $voucher['voucher_no'] . '. ' . qbo_marker($voucherId),
            'Line' => array_map(static fn(array $line): array => [
                'DetailType' => 'AccountBasedExpenseLineDetail',
                'Amount' => $line['amount'],
                'Description' => mb_substr($line['text'], 0, 1000),
                'AccountBasedExpenseLineDetail' => ['AccountRef' => ['value' => $line['account']]]
                    + ($line['track'] !== '' ? [($ctx['tracking'] === 'class' ? 'ClassRef' : 'CustomerRef') => ['value' => $line['track']]] : []),
            ], $plan['lines']),
        ];
        if ($ctx['multicurrency']) {
            $body['CurrencyRef'] = ['value' => $currency];
            if ($plan['rate'] !== null) {
                $body['ExchangeRate'] = round($plan['rate'], 10);
            }
        }
        // Recorded first: if this program stops halfway, the voucher is known to be uncertain.
        qbo_record($conn, $voucherId, 'Unsure', null, $requestId, $hash, 'Sending did not finish.', $userId);
        $bill = qbo_api($conn, 'POST', 'bill', ['requestid' => $requestId], $body)['Bill'] ?? [];
        if (empty($bill['Id'])) {
            throw QboError::make('QuickBooks did not confirm the bill.', 0);
        }
    } catch (Throwable $e) {
        // "Failed" means there is certainly no bill; otherwise the voucher stays uncertain.
        $unsure = $e instanceof QboError && ($e->unsure() || $e->fault === 'differs') || (!$looked && $previous && $previous['status'] === 'Unsure');
        qbo_record($conn, $voucherId, $unsure ? 'Unsure' : 'Failed', null, $requestId, $hash, $e->getMessage(), $userId);
        throw $e;
    }
    qbo_record($conn, $voucherId, 'Sent', (string)$bill['Id'], $requestId, $hash, null, $userId);
    return 'sent';
}

/**
 * Sends the chosen vouchers for at most $seconds.
 * @return array{sent:int,linked:int,left:int,failed:array<int,string>,stopped:string}
 */
function qbo_send(mysqli $conn, array $voucherIds, int $userId, int $seconds = 40): array
{
    @set_time_limit(180);
    ignore_user_abort(true);   // a closed browser must not stop between sending and recording
    return qbo_locked($conn, static function () use ($conn, $voucherIds, $userId, $seconds): array {
        $out = ['sent' => 0, 'linked' => 0, 'left' => 0, 'failed' => [], 'stopped' => ''];
        $until = time() + $seconds;
        $ctx = qbo_context($conn);
        foreach (array_unique(array_map('intval', $voucherIds)) as $id) {
            if ($out['stopped'] !== '' || time() >= $until) {
                $out['left']++;
                continue;
            }
            try {
                $out[qbo_send_voucher($conn, $id, $ctx, $userId)]++;
            } catch (Throwable $e) {
                $out['failed'][$id] = $e->getMessage();
                if ($e instanceof QboError && $e->affectsAll()) {
                    $out['stopped'] = $e->getMessage();
                }
            }
        }
        return $out;
    });
}

/**
 * Compares a sent voucher with its bill, after Finance corrected or deleted one
 * of them. Returns what was found.
 */
function qbo_check_voucher(mysqli $conn, int $voucherId, int $userId): string
{
    return qbo_locked($conn, static function () use ($conn, $voucherId, $userId): string {
        $realm = qbo_setting($conn, 'realm_id');
        $sent = qbo_sql($conn, "SELECT * FROM qbo_vouchers WHERE realm_id = ? AND voucher_id = ? AND status = 'Sent'", 'si', $realm, $voucherId)[0] ?? null;
        if (!$sent) {
            throw new RuntimeException('That voucher was not sent.');
        }
        $bill = qbo_query($conn, 'Bill', 'Id = ' . qbo_quote((string)$sent['qbo_id']))[0] ?? null;
        if (!$bill) {
            qbo_sql($conn, 'DELETE FROM qbo_vouchers WHERE realm_id = ? AND voucher_id = ?', 'si', $realm, $voucherId);
            return 'The bill is no longer in QuickBooks. The voucher can be sent again once it is approved.';
        }
        $voucher = qbo_sql($conn, 'SELECT voucher_no, voucher_date, supplier, currency, total_amount, items_json FROM payment_vouchers WHERE id = ?', 'i', $voucherId)[0] ?? null;
        $amount = ($bill['CurrencyRef']['value'] ?? '') . ' ' . number_format((float)($bill['TotalAmt'] ?? 0), 2);
        if (!$voucher || abs((float)$bill['TotalAmt'] - (float)$voucher['total_amount']) >= 0.01) {
            throw new RuntimeException('The bill in QuickBooks is ' . trim($amount) . ', which is not the voucher amount. Correct it there, then check again.');
        }
        qbo_record($conn, $voucherId, 'Sent', (string)$sent['qbo_id'], (string)$sent['request_id'], qbo_voucher_hash($voucher), null, $userId);
        return 'The bill in QuickBooks has the same amount as the voucher (' . trim($amount) . ').';
    });
}

/** Is this voucher in QuickBooks, or possibly there? Such a voucher must not be deleted. */
function qbo_voucher_in_books(mysqli $conn, int $voucherId): bool
{
    $table = $conn->query("SHOW TABLES LIKE 'qbo_vouchers'");
    return $table && $table->num_rows > 0
        && (bool)qbo_sql($conn, "SELECT 1 FROM qbo_vouchers WHERE voucher_id = ? AND status IN ('Sent', 'Unsure') LIMIT 1", 'i', $voucherId);
}
