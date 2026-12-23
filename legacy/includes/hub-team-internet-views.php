<?php
/*
| Hub Team & Internet: Overview, Staff, Guests, Online now, Hotspot views.
| Included by hub-team.php (uses its $conn, $settings, $view, permission
| flags and ht_e()). Forms post to includes/hub-internet-process.php.
| Logic: includes/hub-internet.php.
*/

$hiAction = 'includes/hub-internet-process.php';
$hiAgentVersion = (string)($settings['last_checkin_info']['version'] ?? '');
$hiAgentOld = $hiAgentVersion !== '' && version_compare($hiAgentVersion, '2.1', '<');
$hiOnlineAgent = hubnet_agent_online($settings);
$hiPortalActual = $settings['last_checkin_info']['portal_enabled'] ?? null;

/** Status badge for a staff member / guest. */
$hiPersonBadge = static function (array $p): string {
    if ($p['status'] === 'Suspended') {
        return '<span class="badge badge-danger">Suspended</span>';
    }
    if (!empty($p['valid_until']) && strtotime((string)$p['valid_until']) < time()) {
        return '<span class="badge badge-secondary">Expired</span>';
    }
    return '<span class="badge badge-success">Active</span>';
};
$hiKindBadge = static function (string $kind): string {
    return match ($kind) {
        'member' => '<span class="badge badge-info">Member</span>',
        'staff' => '<span class="badge badge-purple">Staff</span>',
        'guest' => '<span class="badge badge-warning">Guest</span>',
        'equipment' => '<span class="badge badge-success">Equipment</span>',
        default => '<span class="badge badge-secondary">Unknown</span>',
    };
};
/**
 * Internet status of a device in Online now:
 *   registered -> what the IMS wants on pfSense (Pass / Blocked / No access), plus a pfSense error
 *   unknown    -> its manual pfSense entry (Pass / Blocked), else portal sign-in or not signed in
 */
$hiStatusBadge = static function (array $o): string {
    $d = $o['device'] ?? null;
    if ($d) {
        $mode = hubnet_desired_mode($d);
        $badge = match ($mode) {
            'pass' => '<span class="badge badge-success">Pass</span>',
            'block' => '<span class="badge badge-danger">Blocked</span>',
            default => '<span class="badge badge-warning" title="Access period ended, membership inactive or suspended">No access</span>',
        };
        if (($d['pf_state'] ?? '') === 'error') {
            $badge .= ' <span class="badge badge-danger" title="' . ht_e((string)($d['pf_last_error'] ?? '')) . '">pfSense error</span>';
        } elseif ($mode === 'pass' && ($d['pf_state'] ?? '') !== 'connected') {
            $badge .= '<small class="cell-muted">applied at the next check-in</small>';
        }
        return $badge;
    }
    if (!empty($o['pf'])) {
        return ($o['pf']['action'] === 'block' ? '<span class="badge badge-danger">Blocked</span>' : '<span class="badge badge-success">Pass</span>')
            . '<small class="cell-muted">pfSense list</small>';
    }
    return !empty($o['in_portal'])
        ? '<span class="badge badge-info">Portal sign-in</span>'
        : '<span class="badge badge-secondary" title="Not let through: the captive portal holds this device until it signs in or is registered">Not signed in</span>';
};
$hiHidden = static function (string $action, string $view, int $person = 0): string {
    return csrf_field() . '<input type="hidden" name="action" value="' . ht_e($action) . '"><input type="hidden" name="return_view" value="' . ht_e($view) . '">'
        . ($person > 0 ? '<input type="hidden" name="return_person" value="' . $person . '">' : '');
};
?>
<link rel="stylesheet" href="css/hr.css">
<style>
.hi-switch { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.hi-switch form { margin: 0; }
.hi-switch button { width: 100%; height: 100%; text-align: left; padding: 16px; border: 2px solid var(--border); border-radius: var(--radius-lg, 12px); background: var(--surface-card); cursor: pointer; display: flex; gap: 12px; align-items: flex-start; }
.hi-switch button:hover { border-color: var(--brand-500); }
.hi-switch button.is-current { border-color: var(--brand-600); background: var(--brand-50); }
.hi-switch button i { font-size: 22px; margin-top: 2px; }
.hi-switch strong { display: block; color: var(--ink-900); }
.hi-switch span { color: var(--ink-400); font-size: 13px; }
.hi-switch .on i { color: var(--green-fg); } .hi-switch .off i { color: var(--amber-fg); } .hi-switch .unmanaged i { color: var(--ink-300); }
.hi-status { display: flex; flex-wrap: wrap; gap: 8px 18px; margin-top: 12px; font-size: 13px; color: var(--ink-500); }
.hi-charts { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 20px; }
.hi-chart { position: relative; height: 240px; }
.hi-qr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
.hi-qr-box { text-align: center; padding: 16px; border: 1px solid var(--border); border-radius: var(--radius-lg, 12px); }
.hi-qr-box .qr { display: inline-block; padding: 10px; background: #fff; border-radius: 8px; }
.hi-qr-box code { display: block; margin-top: 8px; word-break: break-all; font-size: 12px; }
.hi-steps { margin: 0; padding-left: 20px; line-height: 1.7; }
.hi-person-head { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
/* Compact statistics cards for the hub internet pages. */
.stats-grid.hi-stats { grid-template-columns: repeat(auto-fill, minmax(165px, 1fr)); gap: 10px; margin-bottom: 16px; }
.hi-stats .stat-card { padding: 10px 12px; gap: 10px; border-radius: var(--radius-lg, 12px); box-shadow: var(--shadow-sm, 0 1px 2px rgba(0,0,0,.06)); }
.hi-stats .stat-card:hover { transform: none; }
.hi-stats .stat-icon { width: 34px; height: 34px; font-size: 15px; border-radius: 9px; }
.hi-stats .stat-label { font-size: 10px; }
.hi-stats .stat-value { font-size: 20px; letter-spacing: -.5px; }
@media (max-width: 520px) { .stats-grid.hi-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 900px) { .hi-switch, .hi-charts, .hi-qr { grid-template-columns: 1fr; } }
@media print {
  body.hi-printing > *:not(.hi-poster-host) { display: none !important; }
  .hi-poster-host .hi-poster { display: block !important; }
}
.hi-poster { display: none; text-align: center; font-family: system-ui, sans-serif; padding: 30px; }
.hi-poster h1 { font-size: 34px; margin: 0 0 6px; } .hi-poster p { font-size: 18px; }
.hi-poster .row { display: flex; justify-content: center; gap: 50px; margin-top: 24px; }
.hi-poster .pw { font-size: 26px; font-weight: 800; letter-spacing: 2px; margin-top: 18px; }
</style>

<?php
/* =====================================================================
   OVERVIEW: internet switch, who is online, history
===================================================================== */
if ($view === 'overview'):
    $counts = hubinet_online_counts($conn);
    $history = hubinet_history($conn, 24);
    $peaks = hubinet_daily_peaks($conn, 14);
    $peakToday = 0;
    foreach ($history as $hrow) {
        if (substr($hrow['hour'], 0, 10) === date('Y-m-d')) {
            $peakToday = max($peakToday, $hrow['max']);
        }
    }
    $reg = $conn->query("SELECT
            (SELECT COUNT(*) FROM hub_network_devices) AS devices,
            (SELECT COUNT(*) FROM hub_network_people WHERE kind = 'staff' AND status = 'Active') AS staff,
            (SELECT COUNT(*) FROM hub_network_people WHERE kind = 'guest' AND status = 'Active' AND (valid_until IS NULL OR valid_until >= NOW())) AS guests")->fetch_assoc();
    $mode = $settings['portal_control'];
?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-power-off" aria-hidden="true"></i> Internet control</h3>
        <span class="badge <?= $hiOnlineAgent ? 'badge-success' : 'badge-danger' ?>"><?= $hiOnlineAgent ? 'pfSense checked in ' . ht_e(date('H:i', strtotime((string)$settings['last_checkin_at']))) : 'pfSense not checking in' ?></span>
    </div>
    <div class="card-body">
        <div class="hi-switch">
            <?php foreach ([
                'on' => ['fa-shield-halved', 'Controlled (portal on)', 'Only registered members, staff, allowed devices and hotspot guests get online.'],
                'off' => ['fa-globe', 'Open internet (portal off)', 'The captive portal is switched off: every device gets online, blocks do not apply.'],
                'unmanaged' => ['fa-hand', 'Leave to pfSense', 'The IMS does not switch the portal on or off; it is used as configured on pfSense.'],
            ] as $key => [$icon, $title, $desc]): ?>
                <form method="post" action="<?= $hiAction ?>" <?= $key === 'off' ? 'data-confirm="Switch the captive portal OFF? Every device will get open internet, including blocked ones, until you switch it back on." data-confirm-title="Open internet for everyone" data-confirm-ok="Open internet" data-confirm-danger' : ($key === 'on' ? 'data-confirm="Switch internet control ON? Devices that are not registered will have to sign in through the hotspot." data-confirm-title="Turn internet control on" data-confirm-ok="Turn on"' : '') ?>>
                    <?= $hiHidden('portal_switch', 'overview') ?>
                    <input type="hidden" name="portal" value="<?= $key ?>">
                    <button type="submit" class="<?= $key ?><?= $mode === $key ? ' is-current' : '' ?>" <?= $canSwitch ? '' : 'disabled' ?> aria-pressed="<?= $mode === $key ? 'true' : 'false' ?>">
                        <i class="fas <?= $icon ?>" aria-hidden="true"></i>
                        <div><strong><?= $title ?><?= $mode === $key ? ' | current' : '' ?></strong><span><?= $desc ?></span></div>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>
        <div class="hi-status">
            <span><strong>Portal on pfSense:</strong> <?= $hiPortalActual === null ? 'not reported yet' : ($hiPortalActual ? 'enabled' : 'disabled (open)') ?></span>
            <span><strong>Access control:</strong> <?= $settings['enabled'] ? 'on' : 'off' ?></span>
            <span><strong>Agent:</strong> <?= $hiAgentVersion !== '' ? 'version ' . ht_e($hiAgentVersion) : 'unknown' ?></span>
        </div>
        <?php if ($hiAgentOld || ($hiAgentVersion === '' && $mode !== 'unmanaged')): ?>
            <div class="alert alert-warning" style="margin-top:12px"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> The internet switch and the online-device count need agent 2.1. Copy the new <code>tools/pfsense/ims-cp-agent.php</code> to <code>/root/</code> on pfSense (keep your secret and URL settings).</div>
        <?php endif; ?>
        <?php if (!$canSwitch): ?><p class="cell-muted" style="margin-top:8px">Only administrators and IT can change the internet switch.</p><?php endif; ?>
    </div>
</div>

<div class="stats-grid reports-stats hi-stats">
    <div class="stat-card" data-stat-href="hub-team?view=online"><div class="stat-icon bg-green"><i class="fas fa-signal" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Devices online now</span><span class="stat-value"><?= $counts['total'] ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=online&amp;kind=member"><div class="stat-icon bg-blue"><i class="fas fa-building" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Members' devices online</span><span class="stat-value"><?= $counts['member'] ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=online&amp;kind=staff"><div class="stat-icon bg-purple"><i class="fas fa-id-badge" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Staff devices online</span><span class="stat-value"><?= $counts['staff'] ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=online&amp;kind=guest"><div class="stat-icon bg-amber"><i class="fas fa-user-clock" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Guest devices online</span><span class="stat-value"><?= $counts['guest'] ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=online&amp;kind=unknown"><div class="stat-icon bg-red"><i class="fas fa-circle-question" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Unknown devices online</span><span class="stat-value"><?= $counts['unknown'] ?></span></div></div>
    <div class="stat-card"><div class="stat-icon bg-teal"><i class="fas fa-chart-line" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Peak today</span><span class="stat-value"><?= $peakToday ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=companies&amp;tab=devices"><div class="stat-icon bg-slate"><i class="fas fa-laptop" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Registered devices</span><span class="stat-value"><?= (int)$reg['devices'] ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=guests&amp;status=active"><div class="stat-icon bg-primary"><i class="fas fa-users" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Active staff | guests</span><span class="stat-value"><?= (int)$reg['staff'] ?> | <?= (int)$reg['guests'] ?></span></div></div>
</div>

<div class="hi-charts">
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-chart-column" aria-hidden="true"></i> Devices connected, last 24 hours</h3></div>
        <div class="card-body"><div class="hi-chart"><canvas id="hiHourly" role="img" aria-label="Devices connected per hour over the last 24 hours"></canvas></div></div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-chart-line" aria-hidden="true"></i> Daily peak, 14 days</h3></div>
        <div class="card-body"><div class="hi-chart"><canvas id="hiDaily" role="img" aria-label="Peak connected devices per day over the last 14 days"></canvas></div></div>
    </div>
</div>
<?php if (array_sum(array_column($history, 'max')) === 0): ?>
    <p class="cell-muted">No connection data yet. Counts appear once pfSense runs agent 2.1 and checks in.</p>
<?php endif; ?>
<script>
window.addEventListener('load', function () {
    if (!window.Chart) return;
    var hourly = <?= json_encode($history) ?>, daily = <?= json_encode($peaks) ?>;
    var css = getComputedStyle(document.documentElement);
    var brand = (css.getPropertyValue('--brand-500') || '#f97316').trim(), green = (css.getPropertyValue('--green-fg') || '#15803d').trim();
    new Chart(document.getElementById('hiHourly'), {
        type: 'bar',
        data: { labels: hourly.map(function (r) { return r.hour.slice(11, 16); }),
            datasets: [{ label: 'Peak', data: hourly.map(function (r) { return r.max; }), backgroundColor: brand, borderRadius: 4 },
                       { label: 'Average', data: hourly.map(function (r) { return r.avg; }), type: 'line', borderColor: green, pointRadius: 0, tension: .3 }] },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }, plugins: { legend: { position: 'bottom' } } }
    });
    new Chart(document.getElementById('hiDaily'), {
        type: 'line',
        data: { labels: daily.map(function (r) { return r.day.slice(5); }),
            datasets: [{ label: 'Peak devices', data: daily.map(function (r) { return r.peak; }), borderColor: brand, backgroundColor: brand, tension: .3, fill: false }] },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }, plugins: { legend: { display: false } } }
    });
});
</script>

<?php
/* =====================================================================
   STAFF / GUESTS: list, one person, add / edit, bulk actions
===================================================================== */
elseif ($view === 'staff' || $view === 'guests'):
    $kind = $view === 'staff' ? 'staff' : 'guest';
    $label = $kind === 'staff' ? 'Staff' : 'Guests';
    $personId = (int)($_GET['person'] ?? 0);
    $person = $personId > 0 ? hubinet_person($conn, $personId) : null;
    if ($person && $person['kind'] !== $kind) {
        $person = null;
    }
    $staffCandidates = $kind === 'staff' && $canManage ? hubinet_staff_candidates($conn) : [];

    if ($person):
        $pDevices = hubinet_person_devices($conn, $personId);
        $onlineMacs = array_flip(array_column(hubinet_online($conn), 'mac_address'));
?>
<p><a href="hub-team?view=<?= $view ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> All <?= strtolower($label) ?></a></p>
<div class="card">
    <div class="card-header hi-person-head">
        <h3><i class="fas <?= $kind === 'staff' ? 'fa-id-badge' : 'fa-user-clock' ?>" aria-hidden="true"></i> <?= ht_e($person['full_name']) ?> <?= $hiPersonBadge($person) ?></h3>
        <?php if ($canControl || ($canManage && $kind === 'guest')): ?>
        <div class="ht-actions">
            <?php if ($canManage && $kind === 'guest'): ?>
                <button type="button" class="btn btn-sm btn-primary" onclick="openModal('hiToMemberModal')"><i class="fas fa-building-user" aria-hidden="true"></i> Make member</button>
            <?php endif; ?>
            <?php if ($canControl): foreach (['block' => ['Disconnect all', 'fa-ban', 'btn-danger'], 'auto' => ['Automatic', 'fa-wifi', 'btn-soft'], 'allow' => ['Always on', 'fa-check', 'btn-soft']] as $m => [$t, $i, $c]): ?>
                <form method="post" action="<?= $hiAction ?>" class="ht-inline"><?= $hiHidden('person_access', $view, $personId) ?><input type="hidden" name="person_id" value="<?= $personId ?>"><input type="hidden" name="mode" value="<?= $m ?>"><button class="btn btn-sm <?= $c ?>"><i class="fas <?= $i ?>" aria-hidden="true"></i> <?= $t ?></button></form>
            <?php endforeach; endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form method="post" action="<?= $hiAction ?>" class="hr-form-grid">
            <?= $hiHidden('save_person', $view, $personId) ?>
            <input type="hidden" name="person_id" value="<?= $personId ?>">
            <div class="form-group"><label>Name</label><input name="full_name" class="form-control" maxlength="150" required value="<?= ht_e($person['full_name']) ?>" <?= $canManage ? '' : 'disabled' ?>></div>
            <div class="form-group"><label>Phone</label><input name="phone" class="form-control" maxlength="40" value="<?= ht_e($person['phone']) ?>" <?= $canManage ? '' : 'disabled' ?>></div>
            <div class="form-group"><label>Email</label><input type="email" name="email" class="form-control" maxlength="190" value="<?= ht_e($person['email']) ?>" <?= $canManage ? '' : 'disabled' ?>></div>
            <div class="form-group"><label><?= $kind === 'staff' ? 'Department / note' : 'Organisation' ?></label><input name="organisation" class="form-control" maxlength="150" value="<?= ht_e($person['organisation']) ?>" <?= $canManage ? '' : 'disabled' ?>></div>
            <?php if ($kind === 'guest'): ?>
                <div class="form-group"><label>Access until</label><input type="datetime-local" name="valid_until" class="form-control" value="<?= $person['valid_until'] ? ht_e(date('Y-m-d\TH:i', strtotime((string)$person['valid_until']))) : '' ?>" <?= $canManage ? '' : 'disabled' ?>><p class="form-hint">Empty = no expiry.</p></div>
            <?php endif; ?>
            <div class="form-group"><label>Status</label><select name="status" class="form-control" <?= $canManage ? '' : 'disabled' ?>><option<?= $person['status'] === 'Active' ? ' selected' : '' ?>>Active</option><option<?= $person['status'] === 'Suspended' ? ' selected' : '' ?>>Suspended</option></select></div>
            <div class="form-group is-wide"><label>Note</label><input name="note" class="form-control" maxlength="255" value="<?= ht_e($person['note']) ?>" <?= $canManage ? '' : 'disabled' ?>></div>
            <?php if ($canManage): ?><div class="form-group is-wide"><button class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save</button></div><?php endif; ?>
        </form>
        <p class="cell-muted">Added <?= ht_e(date('j M Y, H:i', strtotime((string)$person['created_at']))) ?><?= $person['source'] === 'hotspot' ? ' through the guest hotspot' : '' ?>.</p>
    </div>
</div>

<div class="card">
    <div class="card-header"><h3><i class="fas fa-laptop" aria-hidden="true"></i> Devices (<?= count($pDevices) ?>)</h3></div>
    <div class="card-body">
        <?php if ($canManage): ?>
        <form method="post" action="<?= $hiAction ?>" style="margin-bottom:12px">
            <?= $hiHidden('add_person_device', $view, $personId) ?>
            <input type="hidden" name="person_id" value="<?= $personId ?>">
            <?= hubinet_device_rows('hiAddDevices', true, 'Add devices', 1, hubinet_unregistered_online($conn)) ?>
            <button class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save devices</button>
        </form>
        <?php endif; ?>
        <?php if (!$pDevices): ?>
            <p class="cell-muted">No devices yet.</p>
        <?php else: ?>
        <div class="table-responsive"><table class="table table-stack">
            <thead><tr><th>Device</th><th>Mode</th><th>Speed</th><th>pfSense</th><th>Online</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($pDevices as $d): ?>
                <tr>
                    <td data-label="Device"><code><?= ht_e($d['mac_address']) ?></code><?= $d['label'] ? '<small class="cell-muted">' . ht_e($d['label']) . '</small>' : '' ?></td>
                    <td data-label="Mode"><?= ht_e(ht_mode_label((string)$d['access_mode'])) ?></td>
                    <td data-label="Speed"><?= hubinet_speed_cell($d, $canControl, 'view=' . $view . '&person=' . $personId) ?></td>
                    <td data-label="pfSense"><?= ht_state_badge($d) ?></td>
                    <td data-label="Online"><?= isset($onlineMacs[hubnet_normalize_mac((string)$d['mac_address'])]) ? '<span class="badge badge-success">Online</span>' : '<span class="cell-muted">-</span>' ?></td>
                    <td data-label="">
                        <div class="ht-actions">
                        <?php if ($canControl): ?>
                            <?= ht_access_form('device', (int)$d['device_id'], $d['access_mode'] === 'block' ? 'auto' : 'block', $d['access_mode'] === 'block' ? 'Reconnect' : 'Disconnect', $d['access_mode'] === 'block' ? 'fa-wifi' : 'fa-ban', $d['access_mode'] === 'block' ? 'btn-success' : 'btn-danger', 0, true) ?>
                        <?php endif; ?>
                        <?php if ($canManage): ?>
                            <form method="post" action="<?= $hiAction ?>" class="ht-inline" data-confirm="Remove device <?= ht_e($d['mac_address']) ?>?" data-confirm-title="Remove device" data-confirm-ok="Remove" data-confirm-danger>
                                <?= $hiHidden('remove_person_device', $view, $personId) ?><input type="hidden" name="device_id" value="<?= (int)$d['device_id'] ?>">
                                <button class="btn btn-sm btn-soft" title="Remove device"><i class="fas fa-trash" aria-hidden="true"></i></button>
                            </form>
                        <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
</div>

<?php if ($canManage): ?>
<form method="post" action="<?= $hiAction ?>" data-confirm="Remove <?= ht_e($person['full_name']) ?> and all their devices? They lose internet access." data-confirm-title="Remove person" data-confirm-ok="Remove" data-confirm-danger>
    <?= $hiHidden('remove_person', $view) ?><input type="hidden" name="person_id" value="<?= $personId ?>">
    <button class="btn btn-danger"><i class="fas fa-user-minus" aria-hidden="true"></i> Remove <?= ht_e($person['full_name']) ?></button>
</form>
<?php endif; ?>

<?php
    else:
        $pFilters = ['q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100), 'status' => (string)($_GET['status'] ?? ''), 'source' => (string)($_GET['source'] ?? '')];
        $people = hubinet_people($conn, $kind, $pFilters);
?>
<div class="card">
    <div class="card-header">
        <h3><i class="fas <?= $kind === 'staff' ? 'fa-id-badge' : 'fa-user-clock' ?>" aria-hidden="true"></i> <?= $label ?> on the internet</h3>
        <?php if ($canManage): ?><button type="button" class="btn btn-primary btn-sm" onclick="openModal('hiAddPerson')"><i class="fas fa-plus" aria-hidden="true"></i> Add <?= $kind === 'staff' ? 'staff member' : 'guest' ?></button><?php endif; ?>
    </div>
    <div class="card-body">
        <form method="get" action="hub-team" class="filters-bar" role="search">
            <input type="hidden" name="view" value="<?= $view ?>">
            <input type="search" name="q" class="form-control filters-grow" value="<?= ht_e($pFilters['q']) ?>" placeholder="Search name, phone, email<?= $kind === 'guest' ? ', organisation' : '' ?> or MAC" aria-label="Search">
            <select name="status" class="form-control" aria-label="Status">
                <option value="">All</option>
                <?php foreach (['active' => 'Active', 'expired' => 'Expired', 'suspended' => 'Suspended'] as $k => $v): if ($kind === 'staff' && $k === 'expired') continue; ?>
                    <option value="<?= $k ?>"<?= $pFilters['status'] === $k ? ' selected' : '' ?>><?= $v ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($kind === 'guest'): ?>
                <select name="source" class="form-control" aria-label="Source"><option value="">Any source</option><option value="hotspot"<?= $pFilters['source'] === 'hotspot' ? ' selected' : '' ?>>Hotspot sign-ins</option></select>
            <?php endif; ?>
            <button class="btn btn-secondary"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button>
        </form>

        <form method="post" action="<?= $hiAction ?>" data-bulk-scope>
            <?= $hiHidden('people_bulk', $view) ?>
            <div class="table-responsive"><table class="table table-stack hr-table">
                <thead><tr>
                    <?php if ($canManage): ?><th class="hr-sel-col"><input type="checkbox" class="hr-sel-all" aria-label="Select all"></th><?php endif; ?>
                    <th>Name</th><th>Contact</th><th>Devices</th><th>Status</th><?php if ($kind === 'guest'): ?><th>Access until</th><?php endif; ?><th></th>
                </tr></thead>
                <tbody>
                <?php if (!$people): ?>
                    <tr><td colspan="7"><div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>No <?= strtolower($label) ?> registered<?= $pFilters['q'] !== '' || $pFilters['status'] !== '' ? ' match the filter' : ' yet' ?>.</p></div></td></tr>
                <?php endif; ?>
                <?php foreach ($people as $p): ?>
                    <tr>
                        <?php if ($canManage): ?><td data-label="Select"><input type="checkbox" class="hr-sel" name="ids[]" value="<?= (int)$p['person_id'] ?>" aria-label="Select <?= ht_e($p['full_name']) ?>"></td><?php endif; ?>
                        <td data-label="Name"><a class="hr-name" href="hub-team?view=<?= $view ?>&amp;person=<?= (int)$p['person_id'] ?>"><?= ht_e($p['full_name']) ?></a>
                            <small class="cell-muted"><?= ht_e($p['organisation'] ?: ($p['user_role'] ?: '')) ?><?= $p['source'] === 'hotspot' ? ' | hotspot' : '' ?></small></td>
                        <td data-label="Contact"><?= ht_e($p['phone'] ?: '-') ?><small class="cell-muted"><?= ht_e($p['email']) ?></small></td>
                        <td data-label="Devices"><?= (int)$p['device_count'] ?><?= (int)$p['online_count'] ? ' <span class="badge badge-success">' . (int)$p['online_count'] . ' online</span>' : '' ?></td>
                        <td data-label="Status"><?= $hiPersonBadge($p) ?></td>
                        <?php if ($kind === 'guest'): ?><td data-label="Access until"><?= $p['valid_until'] ? ht_e(date('j M Y, H:i', strtotime((string)$p['valid_until']))) : '<span class="cell-muted">No expiry</span>' ?></td><?php endif; ?>
                        <td data-label=""><a class="btn btn-sm btn-soft" href="hub-team?view=<?= $view ?>&amp;person=<?= (int)$p['person_id'] ?>" title="Manage" aria-label="Manage <?= ht_e($p['full_name']) ?>"><i class="fas fa-sliders" aria-hidden="true"></i></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($canManage && $people): ?>
            <div class="hr-bulkbar" data-bulk-bar>
                <span data-bulk-count>None selected</span>
                <button type="submit" name="op" value="activate" class="btn btn-sm btn-secondary" data-bulk-required>Activate</button>
                <button type="submit" name="op" value="suspend" class="btn btn-sm btn-secondary" data-bulk-required data-confirm="Suspend the selected people? Their devices go offline." data-confirm-title="Suspend" data-confirm-ok="Suspend">Suspend</button>
                <?php if ($kind === 'guest'): ?>
                    <select name="hours" class="form-control" aria-label="Extend by"><option value="2">2 hours</option><option value="8" selected>8 hours</option><option value="24">1 day</option><option value="168">1 week</option><option value="720">30 days</option></select>
                    <button type="submit" name="op" value="extend" class="btn btn-sm btn-secondary" data-bulk-required>Extend access</button>
                <?php endif; ?>
                <button type="submit" name="op" value="remove" class="btn btn-sm btn-danger" data-bulk-required data-confirm="Remove the selected people and all their devices?" data-confirm-title="Remove" data-confirm-ok="Remove" data-confirm-danger>Remove</button>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($canManage): ?>
<div id="hiAddPerson" class="modal" role="dialog" aria-modal="true" aria-labelledby="hiAddTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="hiAddTitle">Add <?= $kind === 'staff' ? 'staff member' : 'guest' ?></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('hiAddPerson')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="post" action="<?= $hiAction ?>">
            <div class="modal-body">
                <?= $hiHidden('save_person', $view) ?>
                <input type="hidden" name="kind" value="<?= $kind ?>">
                <div class="hr-form-grid">
                    <?php if ($kind === 'staff'): ?>
                        <div class="form-group is-wide"><label for="hiUser">IMS user</label>
                            <select id="hiUser" name="user_id" class="form-control" data-staff-fill="hiAddPerson"><option value="0">Not an IMS user (type the details below)</option>
                                <?php foreach ($staffCandidates as $c): ?><option value="<?= (int)$c['user_id'] ?>" data-name="<?= ht_e($c['full_name']) ?>" data-email="<?= ht_e($c['email']) ?>" data-phone="<?= ht_e($c['phone']) ?>" data-org="<?= ht_e(trim(($c['job_title'] ?? '') . ($c['job_title'] && $c['department_name'] ? ', ' : '') . ($c['department_name'] ?? ''))) ?>"><?= ht_e($c['full_name']) ?> | <?= ht_e($c['role']) ?></option><?php endforeach; ?>
                            </select><p class="form-hint">Choosing a user fills in their name, email, phone and department from their profile; you can still edit them.</p></div>
                    <?php endif; ?>
                    <div class="form-group"><label for="hiName"><?= $kind === 'staff' ? 'Name' : 'Name (required)' ?></label><input id="hiName" name="full_name" class="form-control" maxlength="150" <?= $kind === 'guest' ? 'required' : '' ?>></div>
                    <div class="form-group"><label for="hiPhone">Phone</label><input id="hiPhone" name="phone" class="form-control" maxlength="40"></div>
                    <div class="form-group"><label for="hiEmail">Email</label><input id="hiEmail" type="email" name="email" class="form-control" maxlength="190"></div>
                    <div class="form-group"><label for="hiOrg"><?= $kind === 'staff' ? 'Department / note' : 'Organisation' ?></label><input id="hiOrg" name="organisation" class="form-control" maxlength="150"></div>
                    <?php if ($kind === 'guest'): ?>
                        <div class="form-group"><label for="hiUntil">Access until</label><input id="hiUntil" type="datetime-local" name="valid_until" class="form-control" value="<?= date('Y-m-d') ?>T23:59"></div>
                        <div class="form-group"><label class="hr-check" style="margin-top:28px"><input type="checkbox" name="no_expiry" value="1" onchange="document.getElementById('hiUntil').disabled=this.checked"> No expiry</label></div>
                    <?php endif; ?>
                    <div class="form-group is-wide"><?= hubinet_device_rows('hiDevices', false, 'Devices (optional)', 1, hubinet_unregistered_online($conn)) ?></div>
                </div>
                <p class="form-hint">Type the MAC address, or open "Pick from devices online now" and click the device.</p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('hiAddPerson')">Cancel</button><button class="btn btn-primary">Add</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($person) && $canManage && $kind === 'guest'):
    $hiMembers = hubinet_member_options($conn);
    $hiPackages = function_exists('hubnet_packages') ? array_filter(hubnet_packages($conn), fn($pk) => !isset($pk['is_active']) || (int)$pk['is_active'] === 1) : [];
    $hiCanNewMember = ims_allowed('hub_operations.manage', ['Administrator', 'Operations/Admin'], 'Add and edit hub members, subscriptions and receipts');
?>
<style>
.hi-choice { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
.hi-choice label { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border: 1.5px solid var(--border); border-radius: var(--radius-lg, 12px); cursor: pointer; background: var(--surface-card); }
.hi-choice label:has(input:checked) { border-color: var(--brand-600); background: var(--brand-50); }
.hi-choice input { margin-top: 3px; }
.hi-choice strong { display: block; color: var(--ink-900); }
.hi-choice span { color: var(--ink-400); font-size: 13px; }
.hi-section-title { font-size: 12px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--ink-400); margin: 4px 0 8px; }
#hiToMemberModal .modal-content { max-width: 680px; }
#hiToMemberModal .modal-body { max-height: calc(100vh - 200px); overflow-y: auto; }
@media (max-width: 560px) { .hi-choice { grid-template-columns: 1fr; } }
</style>
<div id="hiToMemberModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="hiToMemberTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="hiToMemberTitle"><i class="fas fa-building-user" aria-hidden="true"></i> Make <?= ht_e($person['full_name']) ?> a member</h3>
            <button type="button" class="close" aria-label="Close" onclick="closeModal('hiToMemberModal')"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="post" action="<?= $hiAction ?>" id="hiToMemberForm">
            <div class="modal-body">
                <?= $hiHidden('person_to_member', $view, $personId) ?>
                <input type="hidden" name="person_id" value="<?= $personId ?>">
                <p class="form-hint" style="margin-top:0">The guest and their devices move to a member company. Internet access then follows the membership (subscription and seats) instead of the guest access period.</p>

                <div class="hi-section-title">1. Company</div>
                <div class="hi-choice">
                    <label><input type="radio" name="company_choice" value="existing" checked> <div><strong>Existing company</strong><span>Already registered in Hub Operations</span></div></label>
                    <?php if ($hiCanNewMember): ?>
                    <label><input type="radio" name="company_choice" value="new"> <div><strong>New company</strong><span>Register it now as a hub member</span></div></label>
                    <?php endif; ?>
                </div>

                <div data-company="existing">
                    <div class="form-group"><label for="hiToMember" class="required">Member company</label>
                        <select id="hiToMember" name="member_id" class="form-control">
                            <option value="">Choose a company...</option>
                            <?php foreach ($hiMembers as $hm): ?>
                                <option value="<?= (int)$hm['member_id'] ?>"><?= ht_e(($hm['company_name'] ?: $hm['full_name'] ?: 'Member #' . $hm['member_id']) . ($hm['company_name'] && $hm['full_name'] ? ' - ' . $hm['full_name'] : '') . ($hm['membership_number'] ? ' (' . $hm['membership_number'] . ')' : '') . ($hm['membership_status'] !== 'Active' ? ' - ' . $hm['membership_status'] : '')) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (!$hiMembers): ?><p class="form-hint">No member companies yet: choose "New company".</p><?php endif; ?>
                    </div>
                </div>

                <?php if ($hiCanNewMember): ?>
                <div data-company="new" hidden>
                    <div class="hr-form-grid">
                        <div class="form-group"><label for="hiNewCompany" class="required">Company name</label><input id="hiNewCompany" name="new_company_name" class="form-control" maxlength="190" value="<?= ht_e((string)($person['organisation'] ?? '')) ?>"></div>
                        <div class="form-group"><label for="hiNewType">Member type</label><select id="hiNewType" name="new_member_type" class="form-control"><?php foreach (['Startup', 'Corporate', 'Individual', 'Freelancer', 'Student'] as $mt): ?><option><?= $mt ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label for="hiNewName" class="required">Contact person</label><input id="hiNewName" name="new_full_name" class="form-control" maxlength="150" value="<?= ht_e((string)$person['full_name']) ?>"></div>
                        <div class="form-group"><label for="hiNewEmail" class="required">Email (member login)</label><input id="hiNewEmail" type="email" name="new_email" class="form-control" maxlength="190" value="<?= ht_e((string)($person['email'] ?? '')) ?>"></div>
                        <div class="form-group"><label for="hiNewPhone">Phone</label><input id="hiNewPhone" type="tel" name="new_phone" class="form-control" maxlength="40" value="<?= ht_e((string)($person['phone'] ?? '')) ?>"></div>
                        <div class="form-group"><label for="hiNewPlan" class="required">Subscription plan</label><select id="hiNewPlan" name="new_plan" class="form-control"><option value="">Choose...</option><?php foreach (['Daily', 'Weekly', 'Monthly', 'Quarterly', 'Annual'] as $pl): ?><option<?= $pl === 'Monthly' ? ' selected' : '' ?>><?= $pl ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label for="hiNewStart">Start date</label><input id="hiNewStart" type="date" name="new_start" class="form-control" value="<?= date('Y-m-d') ?>"></div>
                        <div class="form-group"><label for="hiNewEnd">End date</label><input id="hiNewEnd" type="date" name="new_end" class="form-control" value="<?= date('Y-m-d', strtotime('+1 month -1 day')) ?>"></div>
                        <div class="form-group is-wide"><label for="hiNewPackage">Workspace package <span class="cell-muted">(seats)</span></label><select id="hiNewPackage" name="new_package_id" class="form-control"><option value="0">None yet</option><?php foreach ($hiPackages as $pk): ?><option value="<?= (int)$pk['package_id'] ?>"><?= ht_e($pk['name']) ?> (<?= (int)$pk['max_seats'] ?> seat<?= (int)$pk['max_seats'] === 1 ? '' : 's' ?>)</option><?php endforeach; ?></select><p class="form-hint">Needed to add people as team members. The member gets a login with a temporary password by email; amounts and receipts are managed in Hub Operations.</p></div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="hi-section-title">2. Add <?= ht_e($person['full_name']) ?> as</div>
                <div class="hi-choice">
                    <label><input type="radio" name="as" value="primary" checked> <div><strong>The member themself</strong><span>Their devices become the company's own</span></div></label>
                    <label><input type="radio" name="as" value="team"> <div><strong>A team member</strong><span>Uses one seat of the company's package</span></div></label>
                </div>
                <div class="form-group" data-as="team" hidden><label for="hiToMemberJob">Job title <span class="cell-muted">(optional)</span></label><input id="hiToMemberJob" name="job_title" maxlength="120" class="form-control"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('hiToMemberModal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-check" aria-hidden="true"></i> Make member</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var form = document.getElementById('hiToMemberForm');
    if (!form) return;
    function sync() {
        var company = (form.querySelector('input[name=company_choice]:checked') || {}).value || 'existing';
        var as = (form.querySelector('input[name=as]:checked') || {}).value || 'primary';
        form.querySelectorAll('[data-company]').forEach(function (el) { el.hidden = el.dataset.company !== company; });
        form.querySelectorAll('[data-as]').forEach(function (el) { el.hidden = el.dataset.as !== as; });
        document.getElementById('hiToMember').required = company === 'existing';
        ['hiNewCompany', 'hiNewName', 'hiNewEmail', 'hiNewPlan'].forEach(function (id) { var f = document.getElementById(id); if (f) f.required = company === 'new'; });
    }
    form.addEventListener('change', sync);
    sync();
})();
</script>
<?php endif; ?>

<style>
.hi-usage { margin-top: 4px; min-width: 120px; }
.hi-usage .meter { height: 6px; margin-bottom: 2px; }
.hi-usage small { display: block; font-size: 11px; color: var(--ink-500); white-space: nowrap; }
</style>
<?php
/* =====================================================================
   ONLINE NOW: devices pfSense sees, identified
===================================================================== */
elseif ($view === 'online'):
    $kindFilter = in_array($_GET['kind'] ?? '', ['member', 'staff', 'guest', 'equipment', 'unknown'], true) ? (string)$_GET['kind'] : '';
    // Search: name, MAC, IP, maker, company, device label, portal login, pfSense description.
    $onlineQ = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
    // Manual pfSense MAC entries are listed as unknown devices too (agent 2.4+).
    $online = hubinet_online_filtered($conn, $kindFilter, $onlineQ);
    $counts = hubinet_online_counts($conn);
    $pfOffline = count(array_filter(hubinet_online($conn, 'unknown', true), static fn($o) => !empty($o['offline'])));
    $counts['unknown'] += $pfOffline;
    $counts['total'] += $pfOffline;
    // Data used today (agent 2.7+): bar under the IP, scaled to the heaviest device in the list.
    $usageByMac = hubinet_usage_by_mac($conn);
    $onSort = ($_GET['sort'] ?? '') === 'data' ? 'data' : '';
    $usedToday = static fn(array $o): int => (int)(($usageByMac[$o['mac_address']]['up'] ?? 0) + ($usageByMac[$o['mac_address']]['down'] ?? 0));
    if ($onSort === 'data') {
        usort($online, static fn($a, $b) => $usedToday($b) <=> $usedToday($a));
    }
    $usageMax = 0;
    $usageSum = 0;
    foreach ($online as $o) {
        $usageMax = max($usageMax, $usedToday($o));
        $usageSum += $usedToday($o);
    }
    $onlineTotal = count($online);
    $unknownMatching = count(array_filter($online, static fn($o) => empty($o['device'])));
    $onPerPage = 200;
    $onPages = max(1, (int)ceil($onlineTotal / $onPerPage));
    $onPage = min($onPages, max(1, (int)($_GET['p'] ?? 1)));
    $online = array_slice($online, ($onPage - 1) * $onPerPage, $onPerPage);
    $hiMemberOpts = $canManage ? hubinet_member_options($conn) : [];
    $onlineReturn = 'view=online' . ($kindFilter !== '' ? '&kind=' . $kindFilter : '') . ($onlineQ !== '' ? '&q=' . rawurlencode($onlineQ) : '');
    $peopleForSelect = $canManage ? array_merge(hubinet_people($conn, 'staff', ['status' => 'active']), hubinet_people($conn, 'guest', ['status' => 'active'])) : [];
    $staffCandidates = $canManage ? hubinet_staff_candidates($conn) : [];
    $hiTeamOpts = $canManage ? hubinet_team_options($conn) : [];
?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-signal" aria-hidden="true"></i> Online now (<?= number_format($onlineTotal) ?>)</h3>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <span class="cell-muted"><?= $settings['last_checkin_at'] ? 'As of pfSense check-in at ' . ht_e(date('H:i', strtotime((string)$settings['last_checkin_at']))) : 'pfSense has not checked in yet' ?></span>
            <form method="get" action="hub-team" style="display:flex;gap:6px">
                <input type="hidden" name="view" value="online">
                <?php if ($kindFilter !== ''): ?><input type="hidden" name="kind" value="<?= ht_e($kindFilter) ?>"><?php endif; ?>
                <input type="search" name="q" value="<?= ht_e($onlineQ) ?>" class="form-control" placeholder="Name, MAC, IP, maker, company or pfSense description" aria-label="Search devices online" style="min-width:210px">
                <button class="btn btn-soft" aria-label="Search"><i class="fas fa-search" aria-hidden="true"></i></button>
                <?php if ($onlineQ !== ''): ?><a class="btn btn-soft" href="hub-team?view=online<?= $kindFilter !== '' ? '&amp;kind=' . $kindFilter : '' ?>" aria-label="Clear search"><i class="fas fa-times" aria-hidden="true"></i></a><?php endif; ?>
            </form>
        </div></div>
    <div class="card-body">
        <div class="hr-stage-pills">
            <?php foreach (['' => ['All', $counts['total']], 'member' => ['Members', $counts['member']], 'staff' => ['Staff', $counts['staff']], 'guest' => ['Guests', $counts['guest']], 'equipment' => ['Equipment', $counts['equipment']], 'unknown' => ['Unknown', $counts['unknown']]] as $k => [$t, $n]): ?>
                <a href="hub-team?view=online<?= $k !== '' ? '&amp;kind=' . $k : '' ?>" class="<?= $kindFilter === $k ? 'active' : '' ?>"><?= $t ?> <span class="n"><?= $n ?></span></a>
            <?php endforeach; ?>
        </div>
        <?php if ($hiAgentVersion === '' || version_compare($hiAgentVersion, '2.7', '<')): ?>
            <p class="form-hint"><i class="fas fa-circle-info" aria-hidden="true"></i> Data used per device needs pfSense agent 2.7 (now <?= ht_e($hiAgentVersion !== '' ? $hiAgentVersion : 'not checked in') ?>): replace <code>/root/ims-cp-agent.php</code> on pfSense with the new <code>tools/pfsense/ims-cp-agent.php</code>.</p>
        <?php endif; ?>
        <?php if (!$online): ?>
            <div class="empty-state"><i class="fas fa-wifi" aria-hidden="true"></i><p>No devices reported online<?= $kindFilter !== '' || ($onlineQ ?? '') !== '' ? ' in this group or search' : '' ?>.<?php if ($kindFilter === '' && ($onlineQ ?? '') === ''): ?><br><small>pfSense reports connected devices at every check-in (agent <?= ht_e($hiAgentVersion !== '' ? $hiAgentVersion : 'not checked in yet') ?>; 2.2 or newer recommended). Run <code>/usr/local/bin/php -f /root/ims-cp-agent.php pull</code> on pfSense: it prints how many devices it sees.</small><?php endif; ?></p></div>
        <?php else: ?>
        <form method="post" action="<?= $hiAction ?>" data-bulk-scope>
            <?= $hiHidden('devices_bulk', 'online') ?>
            <div class="table-responsive"><table class="table table-stack hr-table">
                <thead><tr><?php if ($canControl): ?><th class="hr-sel-col"><input type="checkbox" class="hr-sel-all" aria-label="Select all devices"></th><?php endif; ?><th>Device</th><th>Who</th><th>Type</th><th>Status</th><th>
                    <a href="<?= ht_e('hub-team?' . http_build_query(array_filter(['view' => 'online', 'kind' => $kindFilter, 'q' => $onlineQ, 'sort' => $onSort === 'data' ? '' : 'data'], fn($v) => $v !== ''))) ?>" title="<?= $onSort === 'data' ? 'Back to newest first' : 'Sort by data used today' ?>" style="color:inherit;text-decoration:none">IP &amp; data today <i class="fas fa-sort<?= $onSort === 'data' ? '-down' : '' ?>" aria-hidden="true"></i></a></th><th>Joined</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($online as $o): $d = $o['device']; ?>
                    <tr>
                        <?php if ($canControl): ?><td data-label="Select"><?php if ($d): ?><input type="checkbox" class="hr-sel" name="ids[]" value="<?= (int)$d['device_id'] ?>" aria-label="Select <?= ht_e($o['mac_address']) ?>" data-name="<?= ht_e((trim((string)($d['label'] ?? '')) !== '' ? $d['label'] : $o['mac_address']) . ' (' . $d['person_name'] . ')') ?>" data-down="<?= ht_e(hubnet_mbps_label(isset($d['bw_down_kbps']) ? (int)$d['bw_down_kbps'] : null)) ?>" data-up="<?= ht_e(hubnet_mbps_label(isset($d['bw_up_kbps']) ? (int)$d['bw_up_kbps'] : null)) ?>"><?php else: ?><input type="checkbox" class="hr-sel" name="macs[]" value="<?= ht_e($o['mac_address']) ?>" aria-label="Select unknown device <?= ht_e($o['mac_address']) ?>"><?php endif; ?></td><?php endif; ?>
                        <?php
                            $oName = trim((string)($d['label'] ?? '')) ?: trim((string)($o['hostname'] ?? '')) ?: trim((string)($o['pf']['descr'] ?? ''));
                            $oMeta = array_filter([trim((string)($o['vendor'] ?? '')), trim((string)($o['iface'] ?? ''))]);
                        ?>
                        <td data-label="Device">
                            <strong><?= ht_e($oName !== '' ? $oName : (($o['vendor'] ?? '') !== '' ? $o['vendor'] . ' device' : 'Unnamed device')) ?></strong>
                            <?= hubinet_is_random_mac($o['mac_address']) ? ' <span class="badge badge-secondary" title="Private / random MAC address: the device may show a different address on other days or networks">Private MAC</span>' : '' ?>
                            <?= !empty($o['pf']) ? ' <span class="badge badge-info" title="Added by hand on pfSense (Captive Portal &gt; MACs)">pfSense list</span>' . ($o['pf']['action'] === 'block' ? ' <span class="badge badge-danger">Blocked on pfSense</span>' : '') : '' ?>
                            <small class="cell-muted"><code><?= ht_e($o['mac_address']) ?></code><?= $oMeta ? ' | ' . ht_e(implode(' / ', $oMeta)) : '' ?></small>
                            <?php if ($d && ($o['hostname'] ?? '') !== '' && $o['hostname'] !== $d['label']): ?><small class="cell-muted">Device name: <?= ht_e($o['hostname']) ?></small><?php endif; ?>
                            <?= $d ? '<div style="margin-top:4px">' . hubinet_speed_cell($d, $canControl, $onlineReturn) . '</div>' : '' ?>
                        </td>
                        <td data-label="Who">
                            <?php if ($d): ?>
                                <?php if ($d['owner_kind'] === 'member'): ?>
                                    <a href="hub-team?member_id=<?= (int)$d['member_id'] ?>"><?= ht_e($d['person_name']) ?></a><small class="cell-muted"><?= ht_e($d['company_name']) ?></small>
                                <?php else: ?>
                                    <a href="hub-team?view=<?= $d['owner_kind'] === 'staff' ? 'staff' : 'guests' ?>&amp;person=<?= (int)$d['person_id'] ?>"><?= ht_e($d['person_name']) ?></a>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="cell-muted"><?= $o['portal_user'] ? 'Portal login: ' . ht_e($o['portal_user']) : 'Not registered' ?></span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Type"><?= $hiKindBadge($o['owner_kind']) ?><?= $d && !empty($d['device_type']) ? ' <small class="cell-muted">' . ht_e(HUBINET_DEVICE_TYPES[$d['device_type']] ?? 'Equipment') . '</small>' : '' ?><?= (int)$o['in_portal'] ? ' <span class="badge badge-secondary" title="Signed in through the captive portal">Portal</span>' : '' ?><?= $d && $d['access_mode'] === 'block' ? ' <span class="badge badge-danger">Blocked</span>' : '' ?></td>
                        <td data-label="Status"><?= $hiStatusBadge($o) ?></td>
                        <td data-label="IP &amp; data">
                            <?= ht_e($o['ip_address'] ?: '-') ?>
                            <?php $uU = (int)($usageByMac[$o['mac_address']]['up'] ?? 0); $uD = (int)($usageByMac[$o['mac_address']]['down'] ?? 0); $uT = $uU + $uD; ?>
                            <?php if ($uT > 0): $uPct = $usageMax > 0 ? max(2, (int)round($uT / $usageMax * 100)) : 0; ?>
                                <div class="hi-usage" title="Today: <?= ht_e(hubinet_bytes($uD)) ?> downloaded, <?= ht_e(hubinet_bytes($uU)) ?> uploaded<?= $usageSum > 0 ? ' (' . round($uT / $usageSum * 100) . '% of all data in this list)' : '' ?>. Last 7 days: <?= ht_e(hubinet_bytes((int)($usageByMac[$o['mac_address']]['week'] ?? 0))) ?>.">
                                    <div class="meter"><div class="meter-fill <?= $uPct >= 75 ? 'tone-red' : ($uPct >= 40 ? 'tone-amber' : 'tone-green') ?>" style="width:<?= $uPct ?>%"></div></div>
                                    <small><strong><?= ht_e(hubinet_bytes($uT)) ?></strong> | <i class="fas fa-arrow-down" aria-hidden="true"></i> <?= ht_e(hubinet_bytes($uD)) ?> <i class="fas fa-arrow-up" aria-hidden="true"></i> <?= ht_e(hubinet_bytes($uU)) ?></small>
                                </div>
                            <?php elseif ($d || empty($o['offline'])): ?>
                                <small class="cell-muted" style="display:block">No data today</small>
                            <?php endif; ?>
                        </td>
                        <td data-label="Joined">
                            <?php if (!empty($o['offline'])): ?>
                                <span class="cell-muted">Not online</span>
                            <?php else: $joined = (string)($o['session_started'] ?: $o['first_seen']); ?>
                                <span title="First seen on the network"><?= ht_e(date('d M Y, H:i', strtotime($joined))) ?></span>
                                <?php if (!empty($o['last_seen'])): ?><small class="cell-muted">last seen <?= ht_e(date('H:i', strtotime((string)$o['last_seen']))) ?></small><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($d && !empty($d['created_at'])): ?><small class="cell-muted">registered <?= ht_e(date('d M Y', strtotime((string)$d['created_at']))) ?></small><?php endif; ?>
                        </td>
                        <td data-label=""><span class="hi-row-actions">
                            <?php if ($d && $canControl): ?>
                                <button type="button" class="btn btn-sm btn-soft" onclick="hiEditDevice(this)" title="Edit device" aria-label="Edit device"
                                    data-id="<?= (int)$d['device_id'] ?>" data-mac="<?= ht_e($o['mac_address']) ?>" data-label="<?= ht_e((string)$d['label']) ?>"
                                    data-mode="<?= ht_e((string)$d['access_mode']) ?>" data-down="<?= ht_e(hubnet_mbps_label(isset($d['bw_down_kbps']) ? (int)$d['bw_down_kbps'] : null)) ?>"
                                    data-up="<?= ht_e(hubnet_mbps_label(isset($d['bw_up_kbps']) ? (int)$d['bw_up_kbps'] : null)) ?>"
                                    data-type="<?= ht_e((string)($d['device_type'] ?? '')) ?>"
                                    data-owner="<?= ht_e((string)$d['person_name']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></button>
                            <?php endif; ?>
                            <?php if (!$d && $canManage): ?>
                                <button type="button" class="btn btn-sm btn-primary" title="Register device" aria-label="Register device" onclick="hiRegister(<?= ht_e(json_encode($o['mac_address'])) ?>, <?= ht_e(json_encode(trim((string)($o['pf']['descr'] ?? '')) ?: trim((string)($o['hostname'] ?? '')) ?: trim((string)($o['vendor'] ?? '')))) ?>)"><i class="fas fa-user-plus" aria-hidden="true"></i></button>
                            <?php endif; ?>
                        </span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($onPages > 1): $onUrl = static fn(int $pg) => 'hub-team?' . http_build_query(array_filter(['view' => 'online', 'kind' => $kindFilter, 'q' => $onlineQ, 'sort' => $onSort, 'p' => $pg > 1 ? $pg : ''], fn($v) => $v !== '')); ?>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:10px 0">
                <span class="cell-muted">Page <?= $onPage ?> of <?= $onPages ?> (<?= number_format($onlineTotal) ?> devices)</span>
                <?php if ($onPage > 1): ?><a class="btn btn-sm btn-soft" href="<?= ht_e($onUrl($onPage - 1)) ?>"><i class="fas fa-chevron-left" aria-hidden="true"></i> Previous</a><?php endif; ?>
                <?php if ($onPage < $onPages): ?><a class="btn btn-sm btn-soft" href="<?= ht_e($onUrl($onPage + 1)) ?>">Next <i class="fas fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($canControl): ?>
            <div class="hr-bulkbar" data-bulk-bar style="flex-wrap:wrap;gap:6px">
                <span data-bulk-count>None selected</span>
                <button type="submit" name="mode" value="block" class="btn btn-sm btn-danger" data-bulk-required="Select registered devices first (unknown devices: use Register)." data-confirm="Disconnect the selected devices?" data-confirm-title="Disconnect" data-confirm-ok="Disconnect" data-confirm-danger><i class="fas fa-ban" aria-hidden="true"></i> Disconnect</button>
                <button type="submit" name="mode" value="allow" class="btn btn-sm btn-secondary" data-bulk-required>Always on</button>
                <button type="submit" name="mode" value="auto" class="btn btn-sm btn-secondary" data-bulk-required>Automatic</button>
                <button type="button" class="btn btn-sm btn-secondary" data-bulk-required="Select the devices to limit first." onclick="hiSpeedBulk(this, <?= ht_e(json_encode($onlineReturn)) ?>)"><i class="fas fa-gauge-high" aria-hidden="true"></i> Speed limit for selected</button>
                <span class="cell-muted" style="margin-left:8px;flex-basis:100%">Unknown devices<?= $unknownMatching ? ' (' . number_format($unknownMatching) . ' matching)' : '' ?>:</span>
                <input type="hidden" name="q" value="<?= ht_e($onlineQ) ?>">
                <?php if ($unknownMatching > 0): ?>
                <label class="hr-check" style="display:inline-flex;gap:4px;align-items:center" title="Act on every unknown device matching the filter and search, on all pages">
                    <input type="checkbox" name="all_matching" value="1" id="hiAllUnknown"> all <?= number_format($unknownMatching) ?> unknown matching
                </label>
                <?php endif; ?>
                <?php if ($canManage): ?>
                <select id="hiAssignAs" name="import_as" class="form-control" style="width:auto;display:inline-block;padding:4px 8px;height:auto" aria-label="Assign to"
                        onchange="var v=this.value;document.getElementById('hiAssignMember').hidden=v!=='member';document.getElementById('hiAssignType').hidden=v!=='equipment';document.getElementById('hiAssignPerson').hidden=v!=='existing';">
                    <option value="member">Member company</option>
                    <option value="equipment">Network equipment</option>
                    <option value="guest">Guests (one per device)</option>
                    <option value="staff">Staff (one per device)</option>
                    <option value="existing">Devices of one person</option>
                </select>
                <select id="hiAssignMember" name="member_id" class="form-control" style="width:auto;max-width:260px;display:inline-block;padding:4px 8px;height:auto" aria-label="Member company">
                    <option value="">Choose a member company...</option>
                    <?php foreach ($hiMemberOpts as $hm): ?>
                        <option value="<?= (int)$hm['member_id'] ?>"><?= ht_e(($hm['company_name'] ?: $hm['full_name'] ?: 'Member #' . $hm['member_id']) . ($hm['membership_number'] ? ' (' . $hm['membership_number'] . ')' : '') . ($hm['membership_status'] !== 'Active' ? ' - ' . $hm['membership_status'] : '')) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="hiAssignType" name="equipment_type" class="form-control" style="width:auto;display:inline-block;padding:4px 8px;height:auto" aria-label="Equipment type" hidden>
                    <?php foreach (HUBINET_DEVICE_TYPES as $tk => $tl): ?><option value="<?= $tk ?>"><?= ht_e($tl) ?></option><?php endforeach; ?>
                </select>
                <select id="hiAssignPerson" name="person_id" class="form-control" style="width:auto;display:inline-block;padding:4px 8px;height:auto" aria-label="Person" hidden>
                    <?php foreach ($peopleForSelect as $pp): ?><option value="<?= (int)$pp['person_id'] ?>"><?= ht_e($pp['full_name']) ?> (<?= $pp['kind'] === 'staff' ? 'staff' : 'guest' ?>)</option><?php endforeach; ?>
                </select>
                <button type="submit" name="unknown_op" value="assign" class="btn btn-sm btn-primary" data-unknown-op="Assign"><i class="fas fa-user-tag" aria-hidden="true"></i> Assign</button>
                <?php endif; ?>
                <button type="submit" name="unknown_op" value="block" class="btn btn-sm btn-danger" data-unknown-op="Block and disconnect"><i class="fas fa-ban" aria-hidden="true"></i> Block</button>
                <?php if ($canManage): ?>
                <button type="submit" name="unknown_op" value="delete" class="btn btn-sm btn-outline-danger btn-secondary" data-unknown-op="Delete"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                <?php endif; ?>
            </div>
            <script>
            /* Unknown-device buttons: work with ticked unknown rows or "all matching"; confirm with the count. */
            (function () {
                var all = document.getElementById('hiAllUnknown');
                document.querySelectorAll('[data-unknown-op]').forEach(function (btn) {
                    btn.addEventListener('click', function (e) {
                        var form = btn.form;
                        var picked = form.querySelectorAll('input.hr-sel[name="macs[]"]:checked').length;
                        var n = all && all.checked ? <?= (int)$unknownMatching ?> : picked;
                        if (!n) { e.preventDefault(); (window.hrAlert || alert)('Tick unknown devices, or "all unknown matching".'); return; }
                        if (btn.value === 'assign') {
                            var as = document.getElementById('hiAssignAs');
                            if (as.value === 'member' && !document.getElementById('hiAssignMember').value) { e.preventDefault(); (window.hrAlert || alert)('Choose the member company.'); return; }
                        }
                        var extra = btn.value === 'delete' ? '\n\nThey are removed from the IMS, and devices from the pfSense list are also deleted on pfSense.' : '';
                        if (!confirm(btn.dataset.unknownOp + ' ' + n + ' unknown device' + (n === 1 ? '' : 's') + '?' + extra)) e.preventDefault();
                    });
                });
            })();
            </script>
            </div>
            <?php endif; ?>
        </form>
        <?php endif; ?>
    </div>
</div>

<script>
/* Online now: reload every minute (pfSense checks in every minute) unless rows are selected or a dialog is open. */
(function () {
    var key = 'ims.hubOnlineRefresh', on = true;
    try { on = localStorage.getItem(key) !== '0'; } catch (e) {}
    var head = document.querySelector('.card-header .cell-muted');
    if (head) {
        var label = document.createElement('label');
        label.className = 'cell-muted';
        label.style.cssText = 'display:inline-flex;gap:4px;align-items:center;margin-left:8px;cursor:pointer';
        label.innerHTML = '<input type="checkbox"' + (on ? ' checked' : '') + '> Auto-refresh';
        label.querySelector('input').addEventListener('change', function (e) { on = e.target.checked; try { localStorage.setItem(key, on ? '1' : '0'); } catch (x) {} });
        head.after(label);
    }
    setInterval(function () {
        if (!on || document.hidden) return;
        if (document.querySelector('input.hr-sel:checked, #hiAllUnknown:checked') || document.querySelector('.modal.show, .modal[aria-hidden="false"], .modal.active')) return;
        var a = document.activeElement;
        if (a && /INPUT|SELECT|TEXTAREA/.test(a.tagName) && a.type !== 'checkbox') return;
        location.reload();
    }, 60000);
})();
</script>

<?php if ($canManage): ?>
<div id="hiRegisterModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="hiRegTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="hiRegTitle">Register device <code id="hiRegMac"></code></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('hiRegisterModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="post" action="<?= $hiAction ?>">
            <div class="modal-body">
                <?= $hiHidden('register_online', 'online') ?>
                <input type="hidden" name="mac_address" id="hiRegMacInput">
                <fieldset class="form-group"><legend>Register as</legend>
                    <label class="hr-check" style="display:flex"><input type="radio" name="register_as" value="guest" checked> New guest</label>
                    <label class="hr-check" style="display:flex"><input type="radio" name="register_as" value="staff"> New staff member</label>
                    <label class="hr-check" style="display:flex"><input type="radio" name="register_as" value="member"> Member company (the member or one of their team)</label>
                    <label class="hr-check" style="display:flex"><input type="radio" name="register_as" value="existing"> Device of an existing staff member / guest</label>
                    <label class="hr-check" style="display:flex"><input type="radio" name="register_as" value="equipment"> Network equipment (access point, switch, printer): always online</label>
                    <label class="hr-check" style="display:flex"><input type="radio" name="register_as" value="block"> Block this device</label>
                </fieldset>
                <div class="hr-form-grid" data-reg="guest staff">
                    <div class="form-group" data-reg="staff"><label>IMS user</label><select name="user_id" class="form-control" data-staff-fill="hiRegisterModal"><option value="0">Not an IMS user</option><?php foreach ($staffCandidates as $c): ?><option value="<?= (int)$c['user_id'] ?>" data-name="<?= ht_e($c['full_name']) ?>" data-email="<?= ht_e($c['email']) ?>" data-phone="<?= ht_e($c['phone']) ?>"><?= ht_e($c['full_name']) ?> | <?= ht_e($c['role']) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label>Name</label><input name="full_name" class="form-control" maxlength="150"></div>
                    <div class="form-group"><label>Phone</label><input name="phone" class="form-control" maxlength="40"></div>
                    <div class="form-group" data-reg="guest"><label>Access until</label><input type="datetime-local" name="valid_until" class="form-control" value="<?= date('Y-m-d') ?>T23:59"></div>
                </div>
                <div class="hr-form-grid" data-reg="member" hidden>
                    <div class="form-group"><label for="hiRegMember" class="required">Member company</label>
                        <input id="hiRegMemberSearch" class="form-control" placeholder="Search company, member or number..." autocomplete="off" aria-label="Search member companies" style="margin-bottom:6px">
                        <select id="hiRegMember" name="reg_member_id" class="form-control">
                            <option value="">Choose a member company...</option>
                            <?php foreach ($hiMemberOpts as $hm): ?>
                                <option value="<?= (int)$hm['member_id'] ?>"><?= ht_e(($hm['company_name'] ?: $hm['full_name'] ?: 'Member #' . $hm['member_id']) . ($hm['membership_number'] ? ' (' . $hm['membership_number'] . ')' : '') . ($hm['membership_status'] !== 'Active' ? ' - ' . $hm['membership_status'] : '')) ?></option>
                            <?php endforeach; ?>
                        </select></div>
                    <div class="form-group"><label for="hiRegTeam">Person</label>
                        <select id="hiRegTeam" name="reg_team_member_id" class="form-control"><option value="0">The member (primary contact)</option></select>
                        <p class="form-hint">Access follows the company's membership.</p></div>
                </div>
                <script>window.hiTeamOpts = <?= json_encode((object)$hiTeamOpts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
                <div class="form-group" data-reg="existing" hidden><label>Person</label><select name="person_id" class="form-control"><?php foreach ($peopleForSelect as $pp): ?><option value="<?= (int)$pp['person_id'] ?>"><?= ht_e($pp['full_name']) ?> (<?= ht_e($pp['kind']) ?>)</option><?php endforeach; ?></select></div>
                <div class="form-group" data-reg="equipment" hidden><label>Equipment type</label><select name="equipment_type" class="form-control"><?php foreach (HUBINET_DEVICE_TYPES as $tk => $tl): ?><option value="<?= $tk ?>"><?= ht_e($tl) ?></option><?php endforeach; ?></select></div>
                <div class="form-group" data-reg="guest staff member existing equipment"><label>Device label</label><input name="label" id="hiRegLabel" class="form-control" maxlength="80" placeholder="e.g. Phone, Reception AP"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('hiRegisterModal')">Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
    </div>
</div>
<script>
(function () {
    var modal = document.getElementById('hiRegisterModal');
    function sync() {
        var as = modal.querySelector('input[name=register_as]:checked').value;
        modal.querySelectorAll('[data-reg]').forEach(function (el) { el.hidden = el.dataset.reg.split(' ').indexOf(as) === -1; });
    }
    modal.querySelectorAll('input[name=register_as]').forEach(function (r) { r.addEventListener('change', sync); });
    // Member company: search the list, then offer the company's team members.
    var mSel = document.getElementById('hiRegMember'), tSel = document.getElementById('hiRegTeam'), mSearch = document.getElementById('hiRegMemberSearch');
    if (mSel && tSel) {
        mSel.addEventListener('change', function () {
            tSel.length = 1;
            (window.hiTeamOpts[mSel.value] || []).forEach(function (t) { tSel.add(new Option(t.name + ' (team member)', t.id)); });
        });
        mSearch.addEventListener('input', function () {
            var q = mSearch.value.trim().toLowerCase(), first = null;
            Array.prototype.forEach.call(mSel.options, function (o, i) {
                if (!i) return;
                var hit = q === '' || o.text.toLowerCase().indexOf(q) > -1;
                o.hidden = !hit;
                if (hit && !first) first = o;
            });
            if (q !== '' && first && (mSel.selectedIndex < 1 || mSel.options[mSel.selectedIndex].hidden)) { mSel.value = first.value; mSel.dispatchEvent(new Event('change')); }
        });
        modal.querySelector('form').addEventListener('submit', function (e) {
            var as = modal.querySelector('input[name=register_as]:checked').value;
            if (as === 'member' && !mSel.value) { e.preventDefault(); hrAlert('Choose the member company the device belongs to.', { title: 'Member company' }); }
        });
    }
    window.hiRegister = function (mac, name) {
        document.getElementById('hiRegMac').textContent = mac;
        document.getElementById('hiRegMacInput').value = mac;
        document.getElementById('hiRegLabel').value = name || '';
        sync();
        openModal('hiRegisterModal');
    };
})();
</script>
<?php endif; ?>

<?php
/* =====================================================================
   HOTSPOT: settings, QR codes, poster, pfSense setup
===================================================================== */
elseif ($view === 'hotspot'):
    $wifiPayload = hubinet_wifi_qr_payload($settings);
    $hotspotUrl = hubinet_hotspot_url();
    $hotspotGuests = $conn->query("SELECT COUNT(*) n, SUM(valid_until >= NOW()) active, SUM(created_at >= CURDATE()) today
                                     FROM hub_network_people WHERE kind = 'guest' AND source = 'hotspot'")->fetch_assoc();
    $orgName = (string)(ims_brand()['name'] ?? 'Guest Wi-Fi');
?>
<div class="stats-grid reports-stats hi-stats">
    <div class="stat-card"><div class="stat-icon <?= $settings['hotspot_enabled'] ? 'bg-green' : 'bg-red' ?>"><i class="fas fa-wifi" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Hotspot</span><span class="stat-value"><?= $settings['hotspot_enabled'] ? 'On' : 'Off' ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=guests&amp;source=hotspot&amp;status=active"><div class="stat-icon bg-amber"><i class="fas fa-user-clock" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Hotspot guests with access</span><span class="stat-value"><?= (int)$hotspotGuests['active'] ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=guests&amp;source=hotspot"><div class="stat-icon bg-blue"><i class="fas fa-right-to-bracket" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Sign-ins today</span><span class="stat-value"><?= (int)$hotspotGuests['today'] ?></span></div></div>
    <div class="stat-card" data-stat-href="hub-team?view=online&amp;kind=guest"><div class="stat-icon bg-purple"><i class="fas fa-signal" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Guest devices online</span><span class="stat-value"><?= hubinet_online_counts($conn)['guest'] ?></span></div></div>
</div>

<?php
    $hsTabs = ['join' => ['fa-qrcode', 'Join the guest Wi-Fi'], 'settings' => ['fa-sliders', 'Hotspot settings'], 'pfsense' => ['fa-screwdriver-wrench', 'pfSense setup (once)']];
    $hsTab = array_key_exists($_GET['tab'] ?? '', $hsTabs) ? (string)$_GET['tab'] : 'join';
?>
<div class="card ht-mainnav">
    <nav class="tab-nav" role="tablist" aria-label="Hotspot">
        <?php foreach ($hsTabs as $tk => [$ti, $tl]): ?>
            <a class="tab-btn<?= $hsTab === $tk ? ' active' : '' ?>" role="tab" id="hs-tab-<?= $tk ?>" aria-controls="hs-panel-<?= $tk ?>" aria-selected="<?= $hsTab === $tk ? 'true' : 'false' ?>" href="hub-team?view=hotspot&amp;tab=<?= $tk ?>" data-hs-tab="<?= $tk ?>"><i class="fas <?= $ti ?>" aria-hidden="true"></i> <?= $tl ?></a>
        <?php endforeach; ?>
    </nav>
</div>
<div class="hi-tabpanel" role="tabpanel" id="hs-panel-join" aria-labelledby="hs-tab-join"<?= $hsTab !== 'join' ? ' hidden' : '' ?>>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-qrcode" aria-hidden="true"></i> Join the guest Wi-Fi</h3>
        <button type="button" class="btn btn-sm btn-primary" onclick="hiPrintPoster()"><i class="fas fa-print" aria-hidden="true"></i> Print poster</button></div>
    <div class="card-body">
        <div class="hi-qr">
            <div class="hi-qr-box">
                <h4>1. Scan to join the Wi-Fi</h4>
                <?php if ($wifiPayload !== ''): ?>
                    <div class="qr" id="hiQrWifi"></div>
                    <code>Network: <?= ht_e($settings['wifi_ssid']) ?><?= $settings['wifi_security'] !== 'nopass' && $settings['wifi_key'] !== '' ? ' | Password: ' . ht_e($settings['wifi_key']) : '' ?></code>
                <?php else: ?>
                    <p class="cell-muted">Enter the Wi-Fi network name below to create this QR code.</p>
                <?php endif; ?>
            </div>
            <div class="hi-qr-box">
                <h4>2. Sign in to the hotspot</h4>
                <div class="qr" id="hiQrLink"></div>
                <code><?= ht_e($hotspotUrl) ?></code>
                <?php if ($settings['hotspot_password'] !== ''): ?><p style="margin-top:8px">Hotspot password: <strong><?= ht_e($settings['hotspot_password']) ?></strong></p><?php endif; ?>
                <p class="cell-muted">Phones usually open the sign-in page by themselves after joining the Wi-Fi.</p>
            </div>
        </div>
    </div>
</div>
</div>

<div class="hi-tabpanel" role="tabpanel" id="hs-panel-settings" aria-labelledby="hs-tab-settings"<?= $hsTab !== 'settings' ? ' hidden' : '' ?>>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-sliders" aria-hidden="true"></i> Hotspot settings</h3></div>
    <div class="card-body">
        <form method="post" action="<?= $hiAction ?>" class="hr-form-grid">
            <?= $hiHidden('save_hotspot', 'hotspot') ?>
            <div class="form-group is-wide"><label class="hr-check"><input type="checkbox" name="hotspot_enabled" value="1"<?= $settings['hotspot_enabled'] ? ' checked' : '' ?> <?= $canSettings ? '' : 'disabled' ?>> Guest hotspot is on: unknown devices can sign in at <?= ht_e($hotspotUrl) ?></label><p class="form-hint">When off, guests see a Wi-Fi welcome page and can only get online with a voucher (Vouchers tab).</p></div>
            <div class="form-group"><label for="hiHsPass">Hotspot password</label><input id="hiHsPass" type="text" name="hotspot_password" class="form-control" autocomplete="off" placeholder="<?= $settings['hotspot_password'] !== '' ? 'Leave empty to keep the current one' : 'Empty = no password' ?>" <?= $canSettings ? '' : 'disabled' ?>>
                <?php if ($settings['hotspot_password'] !== ''): ?><label class="hr-check"><input type="checkbox" name="clear_hotspot_password" value="1"> Remove the password (anyone on the Wi-Fi can sign in)</label><?php endif; ?></div>
            <div class="form-group"><label for="hiHsHours">Access lasts (hours)</label><input id="hiHsHours" type="number" name="hotspot_hours" min="1" max="720" class="form-control" value="<?= (int)$settings['hotspot_hours'] ?>" <?= $canSettings ? '' : 'disabled' ?>></div>
            <div class="form-group is-wide"><label class="hr-check"><input type="checkbox" name="hotspot_require_phone" value="1"<?= $settings['hotspot_require_phone'] ? ' checked' : '' ?> <?= $canSettings ? '' : 'disabled' ?>> Guests must give a phone number</label></div>
            <div class="form-group is-wide"><label class="hr-check"><input type="checkbox" name="hotspot_verify" value="1"<?= $settings['hotspot_verify'] ? ' checked' : '' ?> <?= $canSettings ? '' : 'disabled' ?>> Only accept sign-ins from devices pfSense sees on the hub Wi-Fi (recommended: stops anyone outside from whitelisting a device)</label></div>
            <div class="form-group is-wide"><label for="hiLanding">After sign-in, send guests to</label><input id="hiLanding" type="url" name="hotspot_landing_url" class="form-control" maxlength="255" placeholder="<?= ht_e((string)(ims_brand()['website'] ?? 'https://www.example.org')) ?>" value="<?= ht_e($settings['hotspot_landing_url']) ?>" <?= $canSettings ? '' : 'disabled' ?>><p class="form-hint">Empty = the organisation website from System Settings<?= !empty(ims_brand()['website']) ? ' (' . ht_e((string)ims_brand()['website']) . ')' : '' ?>.</p></div>
            <div class="form-group is-wide"><label for="hiHsTerms">Terms of use (optional; guests must accept them)</label><textarea id="hiHsTerms" name="hotspot_terms" class="form-control" rows="3" <?= $canSettings ? '' : 'disabled' ?>><?= ht_e($settings['hotspot_terms']) ?></textarea></div>
            <div class="form-group"><label for="hiSsid">Wi-Fi network name (SSID)</label><input id="hiSsid" name="wifi_ssid" class="form-control" maxlength="64" value="<?= ht_e($settings['wifi_ssid']) ?>" <?= $canSettings ? '' : 'disabled' ?>></div>
            <div class="form-group"><label for="hiSec">Wi-Fi security</label><select id="hiSec" name="wifi_security" class="form-control" <?= $canSettings ? '' : 'disabled' ?>><?php foreach (['WPA' => 'WPA/WPA2/WPA3', 'WEP' => 'WEP', 'nopass' => 'Open (no Wi-Fi password)'] as $k => $v): ?><option value="<?= $k ?>"<?= $settings['wifi_security'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="hiKey">Wi-Fi password</label><input id="hiKey" type="text" name="wifi_key" class="form-control" autocomplete="off" placeholder="<?= $settings['wifi_key'] !== '' ? 'Leave empty to keep the current one' : '' ?>" <?= $canSettings ? '' : 'disabled' ?>><p class="form-hint">Only used for the QR code: set the same password on your access points.</p></div>
            <div class="form-group"><label for="hiGuestDown"><i class="fas fa-arrow-down" aria-hidden="true"></i> Guest download limit (Mbps)</label><input id="hiGuestDown" type="number" name="hotspot_bw_down" min="0.064" max="10000" step="any" class="form-control" placeholder="No limit" value="<?= ht_e(hubnet_mbps_label($settings['hotspot_bw_down_kbps'] ?: null)) ?>" <?= $canSettings ? '' : 'disabled' ?>><p class="form-hint">For devices that sign in on the hotspot or with a voucher. Change one device under its Speed button.</p></div>
            <div class="form-group"><label for="hiGuestUp"><i class="fas fa-arrow-up" aria-hidden="true"></i> Guest upload limit (Mbps)</label><input id="hiGuestUp" type="number" name="hotspot_bw_up" min="0.064" max="10000" step="any" class="form-control" placeholder="No limit" value="<?= ht_e(hubnet_mbps_label($settings['hotspot_bw_up_kbps'] ?: null)) ?>" <?= $canSettings ? '' : 'disabled' ?>><p class="form-hint">Empty = no limit. Applies to new sign-ins.</p></div>
            <div class="form-group is-wide"><h4 style="margin:12px 0 0">Help page</h4><p class="form-hint">Shown to guests at <a href="<?= ht_e($hotspotUrl) ?>?help" target="_blank" rel="noopener"><?= ht_e($hotspotUrl) ?>?help</a> and linked from every sign-in screen. The contacts also appear on the pfSense pages below.</p></div>
            <div class="form-group"><label for="hiHelpPhone">Help phone number</label><input id="hiHelpPhone" type="tel" name="hotspot_help_phone" class="form-control" maxlength="40" placeholder="<?= ht_e((string)(ims_brand()['phone'] ?? '')) ?>" value="<?= ht_e($settings['hotspot_help_phone']) ?>" <?= $canSettings ? '' : 'disabled' ?>><p class="form-hint">Empty = the organisation phone.</p></div>
            <div class="form-group"><label for="hiHelpWa">WhatsApp number</label><input id="hiHelpWa" type="tel" name="hotspot_help_whatsapp" class="form-control" maxlength="40" placeholder="+256 700 000000" value="<?= ht_e($settings['hotspot_help_whatsapp']) ?>" <?= $canSettings ? '' : 'disabled' ?>><p class="form-hint">With the country code. Optional.</p></div>
            <div class="form-group"><label for="hiHelpEmail">Help email</label><input id="hiHelpEmail" type="email" name="hotspot_help_email" class="form-control" maxlength="190" placeholder="<?= ht_e((string)(ims_brand()['email'] ?? '')) ?>" value="<?= ht_e($settings['hotspot_help_email']) ?>" <?= $canSettings ? '' : 'disabled' ?>><p class="form-hint">Empty = the organisation email.</p></div>
            <div class="form-group is-wide"><label for="hiHelp">Help content</label><textarea id="hiHelp" name="hotspot_help" class="form-control" rows="16" style="resize:vertical;min-height:260px" data-default="<?= ht_e(hubinet_default_help($settings)) ?>" <?= $canSettings ? '' : 'disabled' ?>><?= ht_e(trim($settings['hotspot_help']) !== '' ? $settings['hotspot_help'] : hubinet_default_help($settings)) ?></textarea><p class="form-hint">Edit the text freely. Plain text: start a line with <code>## </code> for a heading and <code>- </code> for a bullet; leave an empty line between paragraphs.<?php if ($canSettings): ?> <a href="#" onclick="var t=document.getElementById('hiHelp');if(confirm('Replace the help text with the standard text?')){t.value=t.dataset.default;}return false;">Reset to the standard text</a> | <a href="<?= ht_e($hotspotUrl) ?>?help" target="_blank" rel="noopener">Preview</a><?php endif; ?></p></div>
            <?php if ($canSettings): ?><div class="form-group is-wide"><button class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save hotspot settings</button></div><?php endif; ?>
        </form>
    </div>
</div>
</div>

<div class="hi-tabpanel" role="tabpanel" id="hs-panel-pfsense" aria-labelledby="hs-tab-pfsense"<?= $hsTab !== 'pfsense' ? ' hidden' : '' ?>>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-screwdriver-wrench" aria-hidden="true"></i> pfSense setup (once)</h3></div>
    <div class="card-body">
        <ol class="hi-steps">
            <li>Install agent 2.2 (needed for speed limits): copy <code>tools/pfsense/ims-cp-agent.php</code> to <code>/root/</code> on pfSense (keep your secret and IMS URL).</li>
            <li>Services &gt; Captive Portal &gt; your zone: enable it, enable <strong>MAC filtering</strong>.</li>
            <li><strong>Portal page contents</strong>: upload the <em>sign-in page</em> below. It is branded, sends guests to this sign-in page, and shows a "No internet connection" page when the internet line is down.</li>
            <li><strong>Auth error page contents</strong>: upload the <em>sign-in problem page</em> below.</li>
            <li>Allowed Hostnames: add <code><?= ht_e((string)parse_url($hotspotUrl, PHP_URL_HOST)) ?></code> so guests can reach this sign-in page before they are online.</li>
            <li>Use <strong>Overview &gt; Internet control</strong> to keep the portal on, or switch it off for open internet.</li>
        </ol>
        <?php if ($canSettings): ?>
        <p class="form-hint" style="margin-top:12px">Download again and re-upload after changing the logo, brand colours or help contacts: these pages are stored on pfSense.</p>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="post" action="<?= $hiAction ?>"><?= $hiHidden('download_pfsense_page', 'hotspot') ?><input type="hidden" name="page" value="portal"><button class="btn btn-primary"><i class="fas fa-download" aria-hidden="true"></i> Sign-in page (portal page)</button></form>
            <form method="post" action="<?= $hiAction ?>"><?= $hiHidden('download_pfsense_page', 'hotspot') ?><input type="hidden" name="page" value="error"><button class="btn btn-soft"><i class="fas fa-download" aria-hidden="true"></i> Sign-in problem page (auth error page)</button></form>
        </div>
        <?php endif; ?>
    </div>
</div>
</div>
<script>
/* Hotspot tabs: switch without reloading; the URL keeps the tab for refresh and links. */
document.querySelectorAll('[data-hs-tab]').forEach(function (tab) {
    tab.addEventListener('click', function (e) {
        e.preventDefault();
        var key = tab.getAttribute('data-hs-tab');
        document.querySelectorAll('[data-hs-tab]').forEach(function (t) {
            var on = t === tab;
            t.classList.toggle('active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            document.getElementById('hs-panel-' + t.getAttribute('data-hs-tab')).hidden = !on;
        });
        history.replaceState(null, '', tab.getAttribute('href'));
    });
});
</script>

<div class="hi-poster" id="hiPoster" aria-hidden="true">
    <h1>Free guest Wi-Fi</h1>
    <p><?= ht_e($orgName) ?></p>
    <div class="row">
        <?php if ($wifiPayload !== ''): ?><div><div class="qr" id="hiPosterWifi"></div><p>1. Scan to join <strong><?= ht_e($settings['wifi_ssid']) ?></strong></p></div><?php endif; ?>
        <div><div class="qr" id="hiPosterLink"></div><p><?= $wifiPayload !== '' ? '2. ' : '' ?>Sign in at the page that opens</p></div>
    </div>
    <?php if ($settings['hotspot_password'] !== ''): ?><p class="pw">Hotspot password: <?= ht_e($settings['hotspot_password']) ?></p><?php endif; ?>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" integrity="sha384-3zSEDfvllQohrq0PHL1fOXJuC/jSOO34H46t6UQfobFOmxE5BpjjaIJY5F2/bMnU" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
(function () {
    var wifi = <?= json_encode($wifiPayload) ?>, link = <?= json_encode($hotspotUrl) ?>;
    function qr(id, text, size) {
        var el = document.getElementById(id);
        if (!el || !text || !window.QRCode) return;
        new QRCode(el, { text: text, width: size, height: size, correctLevel: QRCode.CorrectLevel.M });
    }
    qr('hiQrWifi', wifi, 200); qr('hiQrLink', link, 200);
    qr('hiPosterWifi', wifi, 280); qr('hiPosterLink', link, 280);
    window.hiPrintPoster = function () {
        var poster = document.getElementById('hiPoster');
        var host = document.createElement('div');
        host.className = 'hi-poster-host';
        host.appendChild(poster.cloneNode(true));
        document.body.appendChild(host);
        document.body.classList.add('hi-printing');
        var done = function () { document.body.classList.remove('hi-printing'); host.remove(); window.removeEventListener('afterprint', done); };
        window.addEventListener('afterprint', done);
        setTimeout(function () { window.print(); }, 150);
    };
})();
</script>
<?php
/* =====================================================================
   VOUCHERS: internet access codes for day clients
   ===================================================================== */
elseif ($view === 'vouchers'):
    $vStatuses = ['unused' => 'Unused', 'active' => 'In use', 'used' => 'Used up', 'expired' => 'Expired', 'revoked' => 'Cancelled'];
    $vFilters = [
        'status' => array_key_exists($_GET['status'] ?? '', $vStatuses) ? (string)$_GET['status'] : '',
        'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60),
        'batch' => preg_match('/\A[0-9]{6}-[0-9]{6}\z/', (string)($_GET['batch'] ?? '')) ? (string)$_GET['batch'] : '',
    ];
    $vouchers = hubinet_vouchers($conn, $vFilters);
    $vCounts = hubinet_voucher_counts($conn);
    $vNew = !empty($_GET['print']) && $vFilters['batch'] !== '' && $vouchers !== [];
    $vContacts = hubinet_help_contacts($settings);
    $vOrg = (string)(ims_brand()['name'] ?? 'Guest Wi-Fi');
    $vBadge = ['unused' => 'badge-info', 'active' => 'badge-success', 'used' => 'badge-secondary', 'expired' => 'badge-warning', 'revoked' => 'badge-danger'];
    $vQuery = static function (array $over) use ($vFilters): string {
        $q = array_filter(array_merge(['view' => 'vouchers'], $vFilters, $over), fn($v) => $v !== '' && $v !== null);
        return 'hub-team?' . http_build_query($q);
    };
?>
<style>
.hi-vcode { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-weight: 700; letter-spacing: .06em; font-size: 1rem; }
.hi-vsheet { display: none; }
@media print {
    body.hi-vprinting > *:not(.hi-vsheet) { display: none !important; }
    body.hi-vprinting .hi-vsheet { display: grid !important; grid-template-columns: repeat(3, 1fr); gap: 10px; }
    .hi-vcard { border: 1.5px dashed #555; border-radius: 10px; padding: 12px 12px 10px; break-inside: avoid; font: 11px/1.4 system-ui, -apple-system, "Segoe UI", sans-serif; color: #111; }
    .hi-vcard .org { font-weight: 700; font-size: 12px; }
    .hi-vcard .kind { text-transform: uppercase; letter-spacing: .08em; font-size: 9px; color: #555; }
    .hi-vcard .code { font: 700 20px/1.2 ui-monospace, Consolas, monospace; letter-spacing: .08em; margin: 8px 0 6px; padding: 6px 0; text-align: center; border: 1px solid #ccc; border-radius: 6px; }
    .hi-vcard .meta { font-weight: 600; }
    .hi-vcard ol { margin: 6px 0; padding-left: 16px; }
    .hi-vcard .small { font-size: 9.5px; color: #555; }
    @page { margin: 10mm; }
}
</style>

<?php if ($vNew): ?>
<div class="alert alert-success" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
    <span><i class="fas fa-ticket" aria-hidden="true"></i> <?= count($vouchers) ?> new voucher(s) ready. They are selected below.</span>
    <button type="button" class="btn btn-primary btn-sm" onclick="hiPrintVouchers()"><i class="fas fa-print" aria-hidden="true"></i> Print vouchers</button>
</div>
<?php endif; ?>

<div id="hvCreateModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="hvCreateTitle" aria-hidden="true">
    <div class="modal-content" style="max-width:640px">
        <div class="modal-header"><h3 id="hvCreateTitle"><i class="fas fa-ticket" aria-hidden="true"></i> New vouchers</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('hvCreateModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="post" action="<?= $hiAction ?>">
            <div class="modal-body">
                <p class="form-hint" style="margin-top:0">Give a voucher to a day client: they join the Wi-Fi, open any website and enter the code on the sign-in page. The time starts when the code is first used. Vouchers work even when the open guest hotspot is switched off.</p>
                <div class="hr-form-grid">
            <?= $hiHidden('create_vouchers', 'vouchers') ?>
            <div class="form-group"><label for="hvQty">Number of vouchers</label><input id="hvQty" type="number" name="quantity" min="1" max="200" value="1" class="form-control" required></div>
            <div class="form-group"><label for="hvHours">Internet time per voucher</label>
                <select id="hvHours" name="hours" class="form-control" onchange="document.getElementById('hvCustomWrap').hidden = this.value !== '-1'">
                    <?php foreach ([1 => '1 hour', 2 => '2 hours', 4 => '4 hours', 8 => '8 hours', 24 => '1 day', 48 => '2 days', 72 => '3 days', 168 => '1 week', 720 => '30 days', -1 => 'Custom...'] as $hv => $hl): ?>
                        <option value="<?= $hv ?>"<?= $hv === 24 ? ' selected' : '' ?>><?= $hl ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="form-group" id="hvCustomWrap" hidden><label for="hvCustom">Custom time (hours)</label><input id="hvCustom" type="number" name="custom_hours" min="1" max="2160" class="form-control" placeholder="e.g. 6"></div>
            <div class="form-group"><label for="hvDevices">Devices per voucher</label><input id="hvDevices" type="number" name="max_devices" min="1" max="10" value="1" class="form-control" required><p class="form-hint">e.g. 2 for a phone and a laptop.</p></div>
            <div class="form-group"><label for="hvDays">Must be used within (days)</label><input id="hvDays" type="number" name="use_within_days" min="1" max="365" value="7" class="form-control" required></div>
            <div class="form-group"><label for="hvDown"><i class="fas fa-arrow-down" aria-hidden="true"></i> Download limit (Mbps)</label><input id="hvDown" type="number" name="bw_down" min="0.064" max="10000" step="any" class="form-control" placeholder="<?= $settings['hotspot_bw_down_kbps'] ? ht_e(hubnet_mbps_label($settings['hotspot_bw_down_kbps'])) . ' (hotspot default)' : 'No limit' ?>"></div>
            <div class="form-group"><label for="hvUp"><i class="fas fa-arrow-up" aria-hidden="true"></i> Upload limit (Mbps)</label><input id="hvUp" type="number" name="bw_up" min="0.064" max="10000" step="any" class="form-control" placeholder="<?= $settings['hotspot_bw_up_kbps'] ? ht_e(hubnet_mbps_label($settings['hotspot_bw_up_kbps'])) . ' (hotspot default)' : 'No limit' ?>"></div>
            <div class="form-group is-wide"><label for="hvNote">Client or note <span class="cell-muted">(optional)</span></label><input id="hvNote" name="note" maxlength="150" class="form-control" placeholder="e.g. client name, or &quot;Training 21 Nov&quot;"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('hvCreateModal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Create vouchers</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><h3><i class="fas fa-ticket" aria-hidden="true"></i> Vouchers (<?= count($vouchers) ?>)</h3>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <button type="button" class="btn btn-primary" onclick="openModal('hvCreateModal')"><i class="fas fa-plus" aria-hidden="true"></i> New vouchers</button>
        <form method="get" action="hub-team" style="display:flex;gap:6px">
            <input type="hidden" name="view" value="vouchers">
            <?php if ($vFilters['status'] !== ''): ?><input type="hidden" name="status" value="<?= ht_e($vFilters['status']) ?>"><?php endif; ?>
            <input type="search" name="q" value="<?= ht_e($vFilters['q']) ?>" class="form-control" placeholder="Code, client or guest" aria-label="Search vouchers" style="min-width:200px">
            <button class="btn btn-soft" aria-label="Search"><i class="fas fa-search" aria-hidden="true"></i></button>
        </form>
        </div>
    </div>
    <div class="card-body">
        <div class="hr-stage-pills">
            <a href="<?= ht_e($vQuery(['status' => ''])) ?>" class="<?= $vFilters['status'] === '' ? 'active' : '' ?>">All <span class="n"><?= $vCounts['total'] ?></span></a>
            <?php foreach ($vStatuses as $sk => $sl): ?>
                <a href="<?= ht_e($vQuery(['status' => $sk])) ?>" class="<?= $vFilters['status'] === $sk ? 'active' : '' ?>"><?= $sl ?> <span class="n"><?= $vCounts[$sk] ?></span></a>
            <?php endforeach; ?>
        </div>
        <?php if ($vFilters['batch'] !== ''): ?>
            <p class="cell-muted">Showing batch <code><?= ht_e($vFilters['batch']) ?></code> | <a href="<?= ht_e($vQuery(['batch' => '', 'print' => ''])) ?>">Show all vouchers</a></p>
        <?php endif; ?>
        <?php if (!$vouchers): ?>
            <div class="empty-state"><i class="fas fa-ticket" aria-hidden="true"></i><p>No vouchers<?= $vFilters['status'] !== '' || $vFilters['q'] !== '' ? ' match this filter' : ' yet. Click New vouchers to create some' ?>.</p></div>
        <?php else: ?>
        <form method="post" action="<?= $hiAction ?>" data-bulk-scope>
            <?= $hiHidden('vouchers_bulk', 'vouchers') ?>
            <div class="table-responsive"><table class="table table-stack hr-table">
                <thead><tr><th class="hr-sel-col"><input type="checkbox" class="hr-sel-all" aria-label="Select all vouchers"<?= $vNew ? ' checked' : '' ?>></th><th>Code</th><th>Time</th><th>Devices</th><th>Client / note</th><th>Status</th><th>Used by</th><th>Use by</th></tr></thead>
                <tbody>
                <?php foreach ($vouchers as $v): ?>
                    <tr data-code="<?= ht_e(hubinet_voucher_format($v['code'])) ?>" data-time="<?= ht_e(hubinet_voucher_duration((int)$v['hours'])) ?>" data-devices="<?= (int)$v['max_devices'] ?>" data-expires="<?= ht_e(date('j M Y', strtotime((string)$v['expires_at']))) ?>" data-note="<?= ht_e((string)$v['note']) ?>">
                        <td data-label="Select"><input type="checkbox" class="hr-sel" name="ids[]" value="<?= (int)$v['voucher_id'] ?>" aria-label="Select voucher <?= ht_e(hubinet_voucher_format($v['code'])) ?>"<?= $vNew ? ' checked' : '' ?>></td>
                        <td data-label="Code"><span class="hi-vcode"><?= ht_e(hubinet_voucher_format($v['code'])) ?></span></td>
                        <td data-label="Time"><?= ht_e(hubinet_voucher_duration((int)$v['hours'])) ?><?= hubinet_speed_label($v) !== 'No limit' ? '<small class="cell-muted">' . ht_e(hubinet_speed_label($v)) . '</small>' : '' ?></td>
                        <td data-label="Devices"><?= $v['person_id'] ? (int)$v['device_count'] . ' / ' : '' ?><?= (int)$v['max_devices'] ?></td>
                        <td data-label="Client / note"><?= $v['note'] ? ht_e($v['note']) : '<span class="cell-muted">-</span>' ?></td>
                        <td data-label="Status"><span class="badge <?= $vBadge[$v['status']] ?>"><?= ht_e($vStatuses[$v['status']]) ?></span></td>
                        <td data-label="Used by">
                            <?php if ($v['person_id']): ?>
                                <a href="hub-team?view=guests&amp;person=<?= (int)$v['person_id'] ?>"><?= ht_e($v['person_name'] ?: 'Guest') ?></a>
                                <small class="cell-muted"><?= $v['person_phone'] ? ht_e($v['person_phone']) . ' | ' : '' ?>until <?= ht_e(date('j M H:i', strtotime((string)$v['valid_until']))) ?></small>
                            <?php else: ?><span class="cell-muted">Not used</span><?php endif; ?>
                        </td>
                        <td data-label="Use by"><?= ht_e(date('j M Y', strtotime((string)$v['expires_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <div class="hr-bulkbar" data-bulk-bar>
                <span data-bulk-count>None selected</span>
                <button type="button" class="btn btn-sm btn-primary" data-bulk-required="Select the vouchers to print." onclick="hiPrintVouchers()"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
                <button type="submit" name="op" value="revoke" class="btn btn-sm btn-secondary" data-bulk-required data-confirm="Cancel the selected vouchers? Guests using them are disconnected." data-confirm-title="Cancel vouchers" data-confirm-ok="Cancel vouchers"><i class="fas fa-ban" aria-hidden="true"></i> Cancel</button>
                <button type="submit" name="op" value="delete" class="btn btn-sm btn-danger" data-bulk-required data-confirm="Delete the selected vouchers? Guests using them are disconnected. This cannot be undone." data-confirm-title="Delete vouchers" data-confirm-ok="Delete" data-confirm-danger><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>

<script>
window.hiPrintVouchers = function () {
    var rows = Array.prototype.map.call(document.querySelectorAll('input.hr-sel[name="ids[]"]:checked'), function (c) { return c.closest('tr'); });
    if (!rows.length) return;
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; };
    var org = <?= json_encode($vOrg) ?>, ssid = <?= json_encode($settings['wifi_ssid']) ?>, phone = <?= json_encode($vContacts['phone']) ?>;
    var sheet = document.createElement('div');
    sheet.className = 'hi-vsheet';
    sheet.innerHTML = rows.map(function (r) {
        var d = r.dataset;
        return '<div class="hi-vcard"><div class="org">' + esc(org) + '</div><div class="kind">Guest Wi-Fi voucher</div>'
            + '<div class="code">' + esc(d.code) + '</div>'
            + '<div class="meta">' + esc(d.time) + ' of internet | ' + esc(d.devices) + ' device' + (d.devices === '1' ? '' : 's') + '</div>'
            + '<ol><li>Join the Wi-Fi' + (ssid ? ' <strong>' + esc(ssid) + '</strong>' : '') + '</li><li>Open any website</li><li>Enter this code and tap Connect</li></ol>'
            + '<div class="small">Use by ' + esc(d.expires) + '. Time starts at first use.' + (phone ? ' Help: ' + esc(phone) : '') + (d.note ? '<br>' + esc(d.note) : '') + '</div></div>';
    }).join('');
    document.body.appendChild(sheet);
    document.body.classList.add('hi-vprinting');
    var done = function () { document.body.classList.remove('hi-vprinting'); sheet.remove(); window.removeEventListener('afterprint', done); };
    window.addEventListener('afterprint', done);
    setTimeout(function () { window.print(); }, 100);
};
</script>
<?php endif; ?>

<script>
/* Staff: choosing an IMS user fills in their details (name, email, phone, department).
   A field the person typed into is left alone; fields filled by an earlier choice are replaced. */
document.querySelectorAll('select[data-staff-fill]').forEach(function (select) {
    var form = select.form;
    if (!form) return;
    var map = { name: 'full_name', email: 'email', phone: 'phone', org: 'organisation' };
    Object.keys(map).forEach(function (key) {
        var field = form.querySelector('[name="' + map[key] + '"]');
        if (field) field.addEventListener('input', function () { delete field.dataset.autofilled; });
    });
    select.addEventListener('change', function () {
        var opt = select.selectedOptions[0];
        Object.keys(map).forEach(function (key) {
            var field = form.querySelector('[name="' + map[key] + '"]');
            if (!field) return;
            var value = opt && opt.value !== '0' ? (opt.getAttribute('data-' + key) || '') : '';
            if (field.value === '' || field.dataset.autofilled === '1') {
                field.value = value;
                if (value !== '') field.dataset.autofilled = '1'; else delete field.dataset.autofilled;
            }
        });
    });
});
</script>
