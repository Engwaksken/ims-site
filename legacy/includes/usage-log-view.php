<?php
/*
| Web users, Mobile app and Sign-ins tabs of the Activity Log (activity_log.php).
| Figures come from includes/usage-log.php. Expects $conn and $users (the person filter).
*/
require_once __DIR__ . '/usage-log.php';
require_once __DIR__ . '/event-summary.php'; // evs_stat_card()

$ul_e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$ul_days = ul_period($_GET['days'] ?? 30);
$ul_person = max(0, (int)($_GET['person'] ?? 0));
$ul_since = ul_since($ul_days);
$ul_label = UL_PERIODS[$ul_days];
try {
    ul_ensure_table($conn);
} catch (Throwable $e) {
    error_log('usage log: ' . $e->getMessage());
}
$ul_first = ul_first_visit($conn);
$ul_web = ul_totals($conn, 'web', $ul_since, $ul_person);
$ul_app = ul_totals($conn, 'app', $ul_since, $ul_person);
$ul_logins = ul_signin_totals($conn, $ul_since, $ul_person);
$ul_phones = ul_app_phones($conn, $ul_person);

$ul_filter = static function (string $export) use ($ul_e, $ul_days, $ul_person, $users): void { ?>
    <form method="GET" action="activity_log" class="filters-bar" aria-label="Choose period and person">
        <div class="form-group">
            <select name="days" class="form-control" aria-label="Period">
                <?php foreach (UL_PERIODS as $d => $name): ?>
                <option value="<?= $d ?>"<?= $d === $ul_days ? ' selected' : '' ?>><?= $ul_e($name) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <select name="person" class="form-control" aria-label="Person">
                <option value="">Everyone</option>
                <?php foreach ($users as $u): ?>
                <option value="<?= (int)$u['user_id'] ?>"<?= (int)$u['user_id'] === $ul_person ? ' selected' : '' ?>><?= $ul_e($u['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filters-actions">
            <button type="submit" class="btn btn-info"><i class="fas fa-filter" aria-hidden="true"></i> Show</button>
            <a class="btn btn-secondary" href="activity-log-process?<?= $ul_e(http_build_query(['usage_export' => $export, 'days' => $ul_days, 'person' => $ul_person])) ?>"><i class="fas fa-download" aria-hidden="true"></i> Export</a>
        </div>
    </form>
<?php };

$ul_who = static function (array $r) use ($ul_e): string {
    return '<strong>' . $ul_e($r['full_name'] ?? 'Unknown user') . '</strong>'
        . (!empty($r['role']) ? '<br><small class="cell-muted">' . $ul_e($r['role']) . '</small>' : '');
};
$ul_time = static fn(?string $t): string => $t ? date('d M Y, H:i', (int)strtotime($t)) : '-';
$ul_empty = static function (int $cols, string $text) use ($ul_e): string {
    return '<tr><td colspan="' . $cols . '"><div class="empty-state"><i class="fas fa-history" aria-hidden="true"></i><p>' . $ul_e($text) . '</p></div></td></tr>';
};
$ul_limit_note = static function (array $rows): void {
    if (count($rows) >= UL_LIST_LIMIT) {
        echo '<p class="cell-muted">Showing the newest ' . UL_LIST_LIMIT . '. Export gives up to 10,000.</p>';
    }
};
$ul_since_note = 'Visits are kept from ' . ($ul_first ? date('d M Y', (int)strtotime($ul_first)) : 'today')
    . '. A new visit starts after ' . UL_VISIT_GAP_MINUTES . ' minutes without opening a page.';

$ul_visit_table = static function (string $channel, array $rows) use ($ul_e, $ul_who, $ul_time, $ul_empty): void {
    $web = $channel === 'web'; ?>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>Person</th><th>Last active</th><th>Started</th><th>Time spent</th><th>Pages</th><th>Device</th><th><?= $web ? 'Browser' : 'App version' ?></th><th>IP Address</th></tr></thead>
            <tbody>
            <?php if (!$rows): echo $ul_empty(8, $web ? 'No web visits in this period' : 'No mobile app visits in this period'); endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= $ul_who($r) ?></td>
                    <td><?= $ul_time($r['last_seen_at']) ?></td>
                    <td><?= $ul_time($r['started_at']) ?></td>
                    <td><?= $ul_e(ul_minutes($r)) ?></td>
                    <td><?= number_format((int)$r['page_views']) ?></td>
                    <td><?= $ul_e(ul_device_label($r)) ?></td>
                    <td><?= $ul_e($web ? $r['browser'] : ul_version_label((string)($r['app_version'] ?? ''))) ?></td>
                    <td><code class="al-ip"><?= $ul_e($r['ip_address'] ?: '-') ?></code></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php };
?>
<section class="tab-panel" id="alTabWeb" role="tabpanel" aria-labelledby="alTabWeb-btn">
    <?php $ul_filter('web'); ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-circle', 'green', 'Online now', number_format($ul_web['online'])) ?>
        <?= evs_stat_card('fa-calendar-day', 'blue', 'People today', number_format($ul_web['today'])) ?>
        <?= evs_stat_card('fa-users', 'teal', 'People, ' . lcfirst($ul_label), number_format($ul_web['people'])) ?>
        <?= evs_stat_card('fa-door-open', 'purple', 'Visits', number_format($ul_web['visits'])) ?>
        <?= evs_stat_card('fa-file-alt', 'amber', 'Pages opened', number_format($ul_web['pages'])) ?>
        <?= evs_stat_card('fa-mobile-alt', 'slate', 'Visits from a phone browser', number_format($ul_web['handheld']), $ul_web['visits'] ? round($ul_web['handheld'] / $ul_web['visits'] * 100) . '%' : '') ?>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-globe" aria-hidden="true"></i> Web visits</h3></div>
        <div class="card-body">
            <p class="cell-muted"><?= $ul_e($ul_since_note) ?> Online now means a page opened in the last <?= UL_ONLINE_MINUTES ?> minutes.</p>
            <?php $ul_rows_web = ul_visits($conn, 'web', $ul_since, $ul_person); $ul_visit_table('web', $ul_rows_web); $ul_limit_note($ul_rows_web); ?>
        </div>
    </div>
</section>

<section class="tab-panel" id="alTabApp" role="tabpanel" aria-labelledby="alTabApp-btn">
    <?php $ul_filter('app'); ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-circle', 'green', 'Online now', number_format($ul_app['online'])) ?>
        <?= evs_stat_card('fa-calendar-day', 'blue', 'People today', number_format($ul_app['today'])) ?>
        <?= evs_stat_card('fa-users', 'teal', 'People, ' . lcfirst($ul_label), number_format($ul_app['people'])) ?>
        <?= evs_stat_card('fa-door-open', 'purple', 'Visits', number_format($ul_app['visits']), $ul_app['visits'] ? round($ul_app['visits'] / ($ul_app['visits'] + $ul_web['visits']) * 100) . '% of all' : '') ?>
        <?= evs_stat_card('fa-file-alt', 'amber', 'Pages opened', number_format($ul_app['pages'])) ?>
        <?= evs_stat_card('fa-fingerprint', 'slate', 'Fingerprint sign-ins', number_format($ul_logins['app_fingerprint'])) ?>
        <?= evs_stat_card('fa-fingerprint', 'green', 'Phones with fingerprint on', number_format(count(array_filter($ul_phones, static fn(array $p): bool => $p['fingerprint'])))) ?>
        <?= evs_stat_card('fa-bell', 'red', 'Phones with pop-ups on', number_format(count(array_filter($ul_phones, static fn(array $p): bool => $p['popups'])))) ?>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-mobile-alt" aria-hidden="true"></i> Mobile app visits</h3></div>
        <div class="card-body">
            <p class="cell-muted"><?= $ul_e($ul_since_note) ?></p>
            <?php $ul_rows_app = ul_visits($conn, 'app', $ul_since, $ul_person); $ul_visit_table('app', $ul_rows_app); $ul_limit_note($ul_rows_app); ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-code-branch" aria-hidden="true"></i> App versions in use</h3></div>
        <div class="card-body">
            <p class="cell-muted">Each person is counted once, on the version they used last.</p>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>App version</th><th>People</th><th>Last active</th></tr></thead>
                    <tbody>
                    <?php $ul_versions = ul_app_versions($conn, $ul_since, $ul_person); if (!$ul_versions): echo $ul_empty(3, 'No mobile app visits in this period'); endif; ?>
                    <?php foreach ($ul_versions as $v): ?>
                        <tr>
                            <td><?= $ul_e(ul_version_label((string)$v['app_version'])) ?></td>
                            <td><?= number_format((int)$v['people']) ?></td>
                            <td><?= $ul_time($v['last_seen']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-fingerprint" aria-hidden="true"></i> Phones set up for fingerprint or pop-ups</h3></div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Person</th><th>Phone</th><th>Fingerprint sign-in</th><th>Pop-ups</th><th>Set up</th><th>Last used</th></tr></thead>
                    <tbody>
                    <?php if (!$ul_phones): echo $ul_empty(6, 'No phones set up yet'); endif; ?>
                    <?php foreach ($ul_phones as $p): ?>
                        <tr>
                            <td><?= $ul_who($p) ?></td>
                            <td><?= $ul_e($p['device_name']) ?></td>
                            <td><?= $p['fingerprint'] ? 'On' : 'Off' ?></td>
                            <td><?= $p['popups'] ? 'On' : 'Off' ?></td>
                            <td><?= $ul_time($p['added']) ?></td>
                            <td><?= $ul_time($p['used']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-list" aria-hidden="true"></i> Phone models and Android versions</h3></div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Phone</th><th>System</th><th>People</th><th>Visits</th><th>Last active</th></tr></thead>
                    <tbody>
                    <?php $ul_models = ul_app_models($conn, $ul_since, $ul_person); if (!$ul_models): echo $ul_empty(5, 'No mobile app visits in this period'); endif; ?>
                    <?php foreach ($ul_models as $m): ?>
                        <tr>
                            <td><?= $ul_e($m['device_model'] ?: 'Unknown model') ?></td>
                            <td><?= $ul_e($m['os'] ?: '-') ?></td>
                            <td><?= number_format((int)$m['people']) ?></td>
                            <td><?= number_format((int)$m['visits']) ?></td>
                            <td><?= $ul_time($m['last_seen']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>

<section class="tab-panel" id="alTabSignins" role="tabpanel" aria-labelledby="alTabSignins-btn">
    <?php $ul_filter('signins'); ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-sign-in-alt', 'green', 'Sign-ins', number_format($ul_logins['logins'])) ?>
        <?= evs_stat_card('fa-users', 'teal', 'People who signed in', number_format($ul_logins['people'])) ?>
        <?= evs_stat_card('fa-exclamation-triangle', 'red', 'Failed attempts', number_format($ul_logins['failed'])) ?>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-sign-in-alt" aria-hidden="true"></i> Sign-ins and failed attempts</h3></div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Time</th><th>Person</th><th>Action</th><th>Details</th><th>IP Address</th></tr></thead>
                    <tbody>
                    <?php $ul_rows_in = ul_signins($conn, $ul_since, $ul_person); if (!$ul_rows_in): echo $ul_empty(5, 'No sign-ins in this period'); endif; ?>
                    <?php foreach ($ul_rows_in as $r): ?>
                        <tr>
                            <td><?= $ul_time($r['created_at']) ?></td>
                            <td><?= $ul_who($r) ?></td>
                            <td><span class="badge badge-<?= str_starts_with($r['action'], 'Failed') ? 'danger' : 'info' ?>"><?= $ul_e($r['action']) ?></span></td>
                            <td><small><?= $ul_e($r['details'] ?? '-') ?></small></td>
                            <td><code class="al-ip"><?= $ul_e($r['ip_address'] ?? '-') ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php $ul_limit_note($ul_rows_in); ?>
        </div>
    </div>
</section>
