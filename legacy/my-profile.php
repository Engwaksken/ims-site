<?php
$page_title = 'My Employee Profile';
include 'includes/header.php';
require_once __DIR__ . '/includes/employee-profile.php';
employee_ensure_contract_types($conn);

// Any logged-in user can access
$user_id = (int)$_SESSION['user_id'];

// Fetch user's employee profile
$query = "SELECT ed.*, d.department_name,
    u_super.full_name   AS supervisor_name,
    u_approve.full_name AS approved_by_name
    FROM employee_directory ed
    LEFT JOIN departments d       ON ed.department_id = d.department_id
    LEFT JOIN users u_super       ON ed.supervisor_id  = u_super.user_id
    LEFT JOIN users u_approve     ON ed.approved_by    = u_approve.user_id
    WHERE ed.user_id = $user_id";
$result   = $conn->query($query);
$employee = $result->fetch_assoc();

// After a failed save, show what the person typed rather than the stored profile.
$restored_input = false;
if (!empty($_SESSION['profile_form_old']) && is_array($_SESSION['profile_form_old'])) {
    $employee = array_merge($employee ?: ['status' => null], $_SESSION['profile_form_old']);
    $restored_input = true;
}
unset($_SESSION['profile_form_old']);
// A save just went through: the browser copy of the form can be dropped.
$saved_now = !empty($_SESSION['profile_saved_at']);
unset($_SESSION['profile_saved_at']);
$server_updated = !empty($employee['updated_at']) ? strtotime((string)$employee['updated_at']) * 1000 : 0;

// Fetch supervisors
$supervisors = [];
// Active users only: the save handler rejects inactive supervisors.
$result = $conn->query("SELECT user_id, full_name, role FROM users WHERE user_id != $user_id AND is_active = 1 ORDER BY full_name");
while ($result && ($row = $result->fetch_assoc())) $supervisors[] = $row;

// Fetch departments
$departments = [];
$result = $conn->query("SELECT * FROM departments ORDER BY department_name");
while ($result && ($row = $result->fetch_assoc())) $departments[] = $row;

// Upload limits, so the browser can warn before a save the server would drop.
$upload_file_limit = ims_ini_bytes((string)ini_get('upload_max_filesize'));
$upload_post_limit = ims_ini_bytes((string)ini_get('post_max_size'));
$has_signature     = !empty($employee['signature_path']);

// HR and Administrators assign supervisors; staff only see theirs.
$is_hr_manager = ims_allowed('hr.manage', ['Administrator', 'HR'], 'Manage HR operations: employee directory, reminders, policies');
$current_contract = employee_contract_type($employee['contract_type'] ?? '');
$districts = employee_districts();
$current_district = trim((string)($employee['location'] ?? ''));

$is_new = empty($employee['employee_id']);

// Escaped field value. Dates and numbers too: a restored form holds raw input.
$val = static fn(string $field): string => htmlspecialchars((string)($employee[$field] ?? ''), ENT_QUOTES, 'UTF-8');
$esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$status      = (string)($employee['status'] ?? '');
$is_approved = $status === 'Approved';

$documents = [
    ['academic_documents', 'Academic Documents',           'Combine all documents into one file before uploading.', true],
    ['national_id',        'National ID',                  'Clear copy showing the front and back.', true],
    ['cv',                 'CV',                           'Your most recent version.', true],
    ['signed_contract',    'Signed Contract',              '', true],
    ['signed_policies',    'Signed Policies Declaration',  '', true],
    ['cover_letter',       'Cover Letter',                 '', false],
    ['good_conduct_cert',  'Certificate of Good Conduct',  '', false],
    ['residence_map',      'Map to Your Residence',        '', false],
];

$tabs = [
    'personal'   => ['fa-user', 'Personal'],
    'employment' => ['fa-briefcase', 'Employment'],
    'contact'    => ['fa-address-book', 'Contact'],
    'official'   => ['fa-id-card', 'Official'],
    'documents'  => ['fa-file-upload', 'Documents'],
    'sign'       => ['fa-signature', 'Sign & submit'],
];
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'personal';

/** Opening tag and heading of one tab panel. */
$panel = static fn(string $key, string $title, string $intro): string => '<section class="tab-panel mp-panel' . ($tab === $key ? ' active' : '')
    . '" id="mp-tab-' . $key . '" role="tabpanel" aria-labelledby="mp-btn-' . $key . '"><div class="mp-intro"><h2>' . $esc($title) . '</h2><p>' . $esc($intro) . '</p></div>';
?>

<style>
/* My employee profile (mp-) */
/* .alert sets display:flex, which would override the hidden attribute. */
#profileRestored[hidden], #profileFormError[hidden] { display: none; }
.mp-status { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px 32px; }
.mp-status-text { flex: 1 1 320px; min-width: 0; }
.mp-status-text p { margin: 8px 0 0; font-size: 13px; line-height: 1.6; color: var(--ink-400); }
.mp-progress { flex: 0 1 280px; }
.mp-progress-label { display: flex; justify-content: space-between; gap: 12px; margin-bottom: 6px; font-size: 13px; color: var(--ink-400); }
.mp-progress-label strong { color: var(--ink-700); }

/* The shell must not clip, or the action bar cannot stick to the bottom. */
.mp-shell.tab-shell { overflow: visible; }
.mp-shell > .tab-nav { border-radius: var(--radius-xl) var(--radius-xl) 0 0; }
/* Keeps the screen-reader text inside the scrolling tab bar. */
.mp-shell .tab-btn { position: relative; }
.mp-shell .tab-btn .badge { margin-left: 0; }
.mp-shell .tab-btn .badge.mp-todo { background: var(--amber-bg); color: var(--amber-fg); border-color: var(--amber-border); }
.mp-shell .tab-btn .mp-done { color: var(--green-fg); opacity: 1; }
.mp-intro { margin-bottom: 20px; }
.mp-intro h2 { margin: 0 0 4px; font-size: 18px; font-weight: 700; color: var(--ink-700); }
.mp-intro p { margin: 0; font-size: 13px; color: var(--ink-300); }
.mp-sub { margin: 28px 0 14px; padding-top: 20px; border-top: 1px solid var(--ink-50); font-size: 15px; font-weight: 700; color: var(--ink-700); }
.mp-shell .form-row { gap: 4px 20px; }
.mp-shell .form-hint { display: block; margin-top: 6px; }

/* Documents */
.mp-docs { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.mp-doc { display: flex; flex-direction: column; gap: 8px; min-width: 0; padding: 16px; border: 1px solid var(--ink-100); border-radius: var(--radius-lg); }
.mp-doc.is-uploaded { border-color: var(--green-border); }
.mp-doc-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
.mp-doc-head label { margin: 0; font-size: 14px; }
.mp-doc .form-hint { margin: 0; }
.mp-doc-file { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 12px; color: var(--ink-400); }
.mp-doc-file span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.mp-doc .form-control { margin-top: auto; }

/* Signature */
.signature-pad { display: block; width: 100%; max-width: 600px; height: 150px; border: 2px dashed var(--brand-500); border-radius: var(--radius-sm); background: var(--ink-0); cursor: crosshair; touch-action: none; }
.mp-sign-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 10px; }
.mp-sign-actions label.btn { margin: 0; cursor: pointer; text-transform: none; letter-spacing: normal; color: inherit; }
.mp-file-hidden { position: absolute; width: 1px; height: 1px; opacity: 0; }
.mp-file-hidden:focus-visible + .cell-muted { outline: var(--focus-outline); }

/* Action bar: always in reach, whichever tab is open */
.mp-actions { position: sticky; bottom: 0; z-index: 5; padding: 14px 22px; background: var(--surface-card); border-top: 1px solid var(--ink-100); border-radius: 0 0 var(--radius-xl) var(--radius-xl); }
.mp-actions .alert { margin: 0 0 12px; }
.mp-actions-row { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 10px; }
.mp-actions-row > div { display: flex; flex-wrap: wrap; gap: 10px; }

@media (max-width: 760px) { .mp-docs { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 640px) {
    #profileRestored { flex-wrap: wrap; }
    #profileRestored > span { flex: 1 1 220px; }
    #profileRestored > .btn { margin-left: 0 !important; }
    .mp-shell .form-row { grid-template-columns: minmax(0, 1fr); }
    .mp-actions { padding: 10px 14px; }
    .mp-actions-row, .mp-actions-row > div { gap: 8px; }
    .mp-actions-row > div { flex: 1 1 100%; }
    .mp-actions .btn { flex: 1 1 0; justify-content: center; padding-left: 8px; padding-right: 8px; }
}
</style>
<noscript><style>.mp-shell .tab-panel { display: block; } .mp-shell .tab-nav, .mp-progress { display: none; }</style></noscript>

<div class="page-stack">
<div class="page-hero">
    <div>
        <h1><i class="fas fa-id-badge" aria-hidden="true"></i> My Employee Profile</h1>
        <p>Keep your personal, contact and official details up to date for HR.</p>
    </div>
    <?php if (!$is_new): ?>
    <div class="hero-actions">
        <a href="employee-profile-view" class="btn"><i class="fas fa-eye" aria-hidden="true"></i> View profile</a>
    </div>
    <?php endif; ?>
    <div class="hero-actions">
        <a href="user-profile#tab-fingerprint" class="btn"><i class="fas fa-fingerprint" aria-hidden="true"></i> Fingerprint</a>
        <a href="user-profile#tab-notifications" class="btn"><i class="fas fa-bell" aria-hidden="true"></i> Notifications</a>
    </div>
</div>

<!-- Status and progress -->
<?php
$status_badge = ['Approved' => 'badge-success', 'Submitted' => 'badge-info', 'Rejected' => 'badge-danger', 'Draft' => 'badge-warning'][$status] ?? 'badge-secondary';
$approved_ts  = strtotime((string)($employee['approved_at'] ?? ''));
?>
<div class="card">
    <div class="card-body mp-status">
        <div class="mp-status-text">
            <span class="badge <?= $status_badge ?>"><?= $esc($status !== '' ? $status : 'Not started') ?></span>
            <p>
            <?php if ($is_approved): ?>
                Approved<?= !empty($employee['approved_by_name']) ? ' by <strong>' . $val('approved_by_name') . '</strong>' : '' ?><?= $approved_ts ? ' on ' . date('d M Y', $approved_ts) : '' ?>.
                You can still update it, but any change you save, including Save draft, sends it back to HR for approval.
            <?php elseif ($status === 'Submitted'): ?>
                Waiting for HR to review it. You can still make changes.
            <?php elseif ($status === 'Rejected'): ?>
                HR returned your profile. Reason: <strong><?= $esc(trim((string)($employee['rejection_reason'] ?? '')) ?: 'Not specified') ?></strong>. Correct it and submit again.
            <?php else: ?>
                Fill in each tab, then sign and submit it for approval. You can save a draft at any time.
            <?php endif; ?>
            </p>
        </div>
        <div class="mp-progress">
            <div class="mp-progress-label"><span>Required details</span><strong id="mpProgressText" aria-live="polite"></strong></div>
            <div class="meter" aria-hidden="true"><div class="meter-fill" id="mpProgressBar"></div></div>
        </div>
    </div>
</div>

<div id="profileRestored" class="alert alert-info" role="status"<?= $restored_input ? '' : ' hidden' ?>>
    <i class="fas fa-rotate-left" aria-hidden="true"></i>
    <span><?= $restored_input ? 'Your last save did not go through, so what you typed has been put back below.' : 'What you typed earlier was not saved, so it has been put back below.' ?>
    Files and the signature cannot be kept: attach them again, then click <strong>Save draft</strong> or <strong>Submit for approval</strong>.</span>
    <button type="button" class="btn btn-sm btn-secondary" id="profileDiscard" style="margin-left:8px">Discard and show my saved profile</button>
</div>

<form method="POST" action="my-employee-profile-process" enctype="multipart/form-data" id="employeeForm">
    <?php if (!$is_new): ?>
        <input type="hidden" name="employee_id" value="<?= (int)$employee['employee_id'] ?>">
    <?php endif; ?>

    <div class="tab-shell mp-shell">
        <div class="tab-nav" role="tablist" aria-label="Profile sections">
            <?php foreach ($tabs as $key => [$icon, $label]): $on = $tab === $key; ?>
            <button type="button" class="tab-btn<?= $on ? ' active' : '' ?>" role="tab" id="mp-btn-<?= $key ?>" data-mp-tab="<?= $key ?>"
                    aria-controls="mp-tab-<?= $key ?>" aria-selected="<?= $on ? 'true' : 'false' ?>" tabindex="<?= $on ? '0' : '-1' ?>">
                <i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $esc($label) ?> <span data-mp-state></span>
            </button>
            <?php endforeach; ?>
        </div>

        <div class="tab-panels">

            <!-- Personal -->
            <?= $panel('personal', 'Personal information', 'Fields marked * are required to submit your profile.') ?>
                <div class="form-group">
                    <label for="full_name" class="required">Full Name</label>
                    <input type="text" id="full_name" name="full_name" class="form-control" required autocomplete="name" value="<?= $val('full_name') ?>">
                    <span class="form-hint">Exactly as it appears on your legal documents.</span>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label for="gender" class="required">Gender</label>
                        <select id="gender" name="gender" class="form-control" required>
                            <option value="">Select Gender</option>
                            <?php foreach (['Male', 'Female'] as $g): ?>
                            <option value="<?= $g ?>"<?= ($employee['gender'] ?? '') === $g ? ' selected' : '' ?>><?= $g ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="date_of_birth">Date of Birth</label>
                        <input type="date" id="date_of_birth" name="date_of_birth" class="form-control" value="<?= $val('date_of_birth') ?>">
                    </div>
                    <div class="form-group">
                        <label for="nationality">Nationality</label>
                        <input type="text" id="nationality" name="nationality" class="form-control" value="<?= $val('nationality') ?>">
                    </div>
                </div>
            </section>

            <!-- Employment -->
            <?= $panel('employment', 'Employment', 'Your role and contract, as written on your contract.') ?>
                <div class="form-row">
                    <div class="form-group">
                        <label for="job_title" class="required">Job Title</label>
                        <input type="text" id="job_title" name="job_title" class="form-control" required value="<?= $val('job_title') ?>">
                    </div>
                    <div class="form-group">
                        <label for="department_id"<?= $departments ? ' class="required"' : '' ?>>Department</label>
                        <select id="department_id" name="department_id" class="form-control"<?= $departments ? ' required' : ' disabled' ?>>
                            <option value="">Select Department</option>
                            <?php foreach ($departments as $dept): ?>
                            <option value="<?= (int)$dept['department_id'] ?>"<?= ($employee['department_id'] ?? '') == $dept['department_id'] ? ' selected' : '' ?>><?= $esc($dept['department_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (!$departments): ?>
                        <span class="form-hint">HR has not set up departments yet. You can still submit; HR will add your department.</span>
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label for="contract_type" class="required">Contract Type</label>
                        <select id="contract_type" name="contract_type" class="form-control" required>
                            <option value="">Select Contract Type</option>
                            <?php foreach (EMPLOYEE_CONTRACT_TYPES as $ct): ?>
                            <option value="<?= $ct ?>"<?= $current_contract === $ct ? ' selected' : '' ?>><?= $ct ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <?php if ($is_hr_manager): ?>
                        <label for="supervisor_id" class="required">Manager / Supervisor</label>
                        <select id="supervisor_id" name="supervisor_id" class="form-control" required aria-describedby="supervisor_hint">
                            <option value="">Select Supervisor</option>
                            <?php foreach ($supervisors as $sup): ?>
                            <option value="<?= (int)$sup['user_id'] ?>"<?= ($employee['supervisor_id'] ?? '') == $sup['user_id'] ? ' selected' : '' ?>><?= $esc($sup['full_name'] . ' - ' . $sup['role']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="form-hint" id="supervisor_hint">Assign other staff members' supervisors in HR Operations.</span>
                        <?php else: ?>
                        <label for="supervisor_display">Manager / Supervisor</label>
                        <input type="text" id="supervisor_display" class="form-control" readonly aria-describedby="supervisor_hint"
                               value="<?= $esc(trim((string)($employee['supervisor_name'] ?? '')) ?: 'Not assigned yet') ?>">
                        <span class="form-hint" id="supervisor_hint">Assigned by HR. Contact HR if your supervisor is missing or wrong.</span>
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label for="start_date" class="required">Start Date</label>
                        <input type="date" id="start_date" name="start_date" class="form-control" required value="<?= $val('start_date') ?>">
                    </div>
                    <div class="form-group">
                        <label for="contract_end_date">Contract End Date</label>
                        <input type="date" id="contract_end_date" name="contract_end_date" class="form-control" aria-describedby="contract_end_hint" value="<?= $val('contract_end_date') ?>">
                        <span class="form-hint" id="contract_end_hint">Leave blank if it has no end date. HR checks it when approving your profile.</span>
                    </div>
                </div>
            </section>

            <!-- Contact and next of kin -->
            <?= $panel('contact', 'Contact information', 'How HR and your colleagues can reach you.') ?>
                <div class="form-row">
                    <div class="form-group">
                        <label for="company_email" class="required">Company Email</label>
                        <input type="email" id="company_email" name="company_email" class="form-control" required value="<?= $val('company_email') ?>">
                    </div>
                    <div class="form-group">
                        <label for="personal_email">Personal Email</label>
                        <input type="email" id="personal_email" name="personal_email" class="form-control" value="<?= $val('personal_email') ?>">
                    </div>
                    <div class="form-group">
                        <label for="phone" class="required">Phone</label>
                        <input type="tel" id="phone" name="phone" class="form-control" required autocomplete="tel" value="<?= $val('phone') ?>">
                    </div>
                    <div class="form-group">
                        <label for="location">District</label>
                        <select id="location" name="location" class="form-control" aria-describedby="location_hint">
                            <option value="">Select District</option>
                            <?php if ($current_district !== '' && !in_array($current_district, $districts, true)): ?>
                            <option value="<?= $esc($current_district) ?>" selected><?= $esc($current_district) ?> (saved earlier)</option>
                            <?php endif; ?>
                            <?php foreach ($districts as $district): ?>
                            <option value="<?= $esc($district) ?>"<?= $current_district === $district ? ' selected' : '' ?>><?= $esc($district) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="form-hint" id="location_hint">The district where you are based.</span>
                    </div>
                </div>
                <div class="form-group">
                    <label for="residence_address">Where do you stay?</label>
                    <textarea id="residence_address" name="residence_address" class="form-control" rows="3" aria-describedby="residence_hint"><?= $val('residence_address') ?></textarea>
                    <span class="form-hint" id="residence_hint">Give clear directions someone could follow to your current home.</span>
                </div>

                <h3 class="mp-sub">Next of kin and dependants</h3>
                <div class="form-row">
                    <div class="form-group">
                        <label for="next_of_kin_name">Next of Kin Name</label>
                        <input type="text" id="next_of_kin_name" name="next_of_kin_name" class="form-control" value="<?= $val('next_of_kin_name') ?>">
                    </div>
                    <div class="form-group">
                        <label for="next_of_kin_relationship">Relationship with Next of Kin</label>
                        <input type="text" id="next_of_kin_relationship" name="next_of_kin_relationship" class="form-control" placeholder="e.g. Spouse, Sibling, Parent" value="<?= $val('next_of_kin_relationship') ?>">
                    </div>
                    <div class="form-group">
                        <label for="has_dependants">Do you have dependants?</label>
                        <select id="has_dependants" name="has_dependants" class="form-control" onchange="toggleDependants()">
                            <?php foreach (['No', 'Yes'] as $yn): ?>
                            <option value="<?= $yn ?>"<?= ($employee['has_dependants'] ?? 'No') === $yn ? ' selected' : '' ?>><?= $yn ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" id="dependants_count_group" style="display:<?= ($employee['has_dependants'] ?? 'No') === 'Yes' ? 'block' : 'none' ?>;">
                        <label for="number_of_dependants">Total Number of Dependants</label>
                        <input type="number" id="number_of_dependants" name="number_of_dependants" class="form-control" min="0" value="<?= (int)($employee['number_of_dependants'] ?? 0) ?>">
                    </div>
                </div>
            </section>

            <!-- Official details -->
            <?= $panel('official', 'Official details', 'Used for payroll, tax and social security.') ?>
                <div class="form-row">
                    <div class="form-group">
                        <label for="nin">National Identification Number (NIN)</label>
                        <input type="text" id="nin" name="nin" class="form-control" value="<?= $val('nin') ?>">
                    </div>
                    <div class="form-group">
                        <label for="ura_tin_number">URA TIN Number</label>
                        <input type="text" id="ura_tin_number" name="ura_tin_number" class="form-control" value="<?= $val('ura_tin_number') ?>">
                    </div>
                    <div class="form-group">
                        <label for="nssf_number">NSSF Number</label>
                        <input type="text" id="nssf_number" name="nssf_number" class="form-control" value="<?= $val('nssf_number') ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label for="bank_details">Bank Details</label>
                    <textarea id="bank_details" name="bank_details" class="form-control" rows="3" placeholder="Bank name, branch, account name and account number"><?= $val('bank_details') ?></textarea>
                </div>
            </section>

            <!-- Documents -->
            <?= $panel('documents', 'Documents', 'PDF, DOC, DOCX, JPG or PNG, up to 10 MB each. Leave a box empty to keep the file already uploaded.') ?>
                <div class="mp-docs">
                    <?php foreach ($documents as [$field, $label, $hint, $needed]):
                        $file_path = (string)($employee[$field . '_path'] ?? ''); ?>
                    <div class="mp-doc<?= $file_path ? ' is-uploaded' : '' ?>">
                        <div class="mp-doc-head">
                            <label for="<?= $field ?>"<?= $needed ? ' class="required"' : '' ?>><?= $esc($label) ?></label>
                            <span class="badge <?= $file_path ? 'badge-success' : ($needed ? 'badge-warning' : 'badge-light') ?>"><?= $file_path ? 'Uploaded' : ($needed ? 'Missing' : 'Optional') ?></span>
                        </div>
                        <?php if ($hint): ?><span class="form-hint"><?= $esc($hint) ?></span><?php endif; ?>
                        <?php if ($file_path): ?>
                        <div class="mp-doc-file">
                            <span title="<?= $esc(basename($file_path)) ?>"><i class="fas fa-file-circle-check" aria-hidden="true"></i> <?= $esc(basename($file_path)) ?></span>
                            <a href="<?= $esc(ims_upload_url($file_path)) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-info" aria-label="View <?= $esc($label) ?>"><i class="fas fa-eye" aria-hidden="true"></i> View</a>
                        </div>
                        <?php endif; ?>
                        <input type="file" id="<?= $field ?>" name="<?= $field ?>" data-profile-doc="<?= $esc($label) ?>" class="form-control"
                               accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"<?= $needed && !$file_path ? ' required' : '' ?>>
                    </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <!-- Sign and submit -->
            <?= $panel('sign', 'Sign and submit', 'Sign to confirm your details, then submit your profile to HR.') ?>
                <div class="alert alert-warning" data-persist>
                    <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                    <span><strong>Declaration:</strong> I hereby certify that all information provided in this form is true and accurate to the best of my knowledge.</span>
                </div>
                <div class="form-group">
                    <label for="signaturePad" class="required">Your Signature</label>
                    <canvas id="signaturePad" class="signature-pad" width="600" height="150"></canvas>
                    <input type="hidden" name="signature_data" id="signature_data">
                    <div class="mp-sign-actions">
                        <button type="button" onclick="clearSignature()" class="btn btn-secondary btn-sm"><i class="fas fa-eraser" aria-hidden="true"></i> Clear Signature</button>
                        <label for="signature_upload" class="btn btn-secondary btn-sm"><i class="fas fa-upload" aria-hidden="true"></i> Upload signature image</label>
                        <input type="file" id="signature_upload" name="signature_upload" class="mp-file-hidden" accept=".png,.jpg,.jpeg,image/png,image/jpeg" data-profile-doc="Signature image">
                        <span id="signatureUploadName" class="cell-muted"></span>
                    </div>
                    <span class="form-hint"><?= $has_signature ? 'Your saved signature is shown. To replace it, clear it and sign again, or upload an image.' : 'Sign in the box with your finger, pen or mouse, or upload a photo or scan of your signature (PNG or JPG, max 2 MB).' ?></span>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label for="form_completion_date">Date of Completing this Form</label>
                        <input type="date" id="form_completion_date" name="form_completion_date" class="form-control" value="<?= date('Y-m-d') ?>" readonly>
                    </div>
                </div>
            </section>

        </div>

        <div class="mp-actions">
            <div id="profileFormError" class="alert alert-danger" role="alert" data-persist hidden></div>
            <div class="mp-actions-row">
                <div>
                    <button type="button" class="btn btn-secondary" id="mpBack"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                    <button type="button" class="btn btn-secondary" id="mpNext">Next <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                </div>
                <div>
                    <button type="submit" name="save_draft" value="1" class="btn btn-soft" formnovalidate><i class="fas fa-save" aria-hidden="true"></i> Save draft</button>
                    <button type="submit" name="submit_profile" value="1" class="btn btn-primary" id="mpSubmit"><i class="fas fa-paper-plane" aria-hidden="true"></i> <?= $is_approved ? 'Update &amp; re-submit' : 'Submit for approval' ?></button>
                </div>
            </div>
        </div>
    </div>
</form>
</div>

<script src="https://cdn.jsdelivr.net/npm/signature_pad@4.0.0/dist/signature_pad.umd.min.js" integrity="sha384-WlgD02h8MN9icrgEOX8hj4xb9fs/MgaMecdLh5G2cdgDLPn1DNJSm6o2/MMVPt7m" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
/* -- Dependants toggle ----------------------------- */
function toggleDependants() {
    const val   = document.getElementById('has_dependants').value;
    const grp   = document.getElementById('dependants_count_group');
    grp.style.display = val === 'Yes' ? 'block' : 'none';
    if (val === 'No') document.getElementById('number_of_dependants').value = '0';
}

/* -- Signature pad --------------------------------- */
const canvas        = document.getElementById('signaturePad');
const profileForm   = document.getElementById('employeeForm');
const formError     = document.getElementById('profileFormError');
const FILE_LIMIT    = <?= (int)$upload_file_limit ?>;
const POST_LIMIT    = <?= (int)$upload_post_limit ?>;
let   savedSignature = <?= $has_signature ? 'true' : 'false' ?>;
const signaturePad  = new SignaturePad(canvas, { backgroundColor: 'rgb(255,255,255)' });
const sigUpload     = document.getElementById('signature_upload');
const sigUploadName = document.getElementById('signatureUploadName');
let   uploadedSigImg = null; // preview of a chosen signature image

// Drawing over the saved or uploaded signature starts a new one.
signaturePad.addEventListener('beginStroke', function () {
    if (savedSignature || uploadedSigImg) {
        savedSignature = false;
        clearSignatureUpload();
        signaturePad.clear();
    }
});

function clearSignatureUpload() {
    uploadedSigImg = null;
    sigUpload.value = '';
    sigUploadName.textContent = '';
}

function drawImageFit(img) {
    const scale = Math.min(canvas.offsetWidth / img.width, canvas.offsetHeight / img.height, 1);
    const w = img.width * scale, h = img.height * scale;
    canvas.getContext('2d').drawImage(img, (canvas.offsetWidth - w) / 2, (canvas.offsetHeight - h) / 2, w, h);
}

sigUpload.addEventListener('change', function () {
    const file = sigUpload.files && sigUpload.files[0];
    formError.hidden = true;
    if (!file) { clearSignatureUpload(); return; }
    if (!/^image\/(png|jpeg)$/.test(file.type)) {
        clearSignatureUpload();
        showFormError('The signature must be a PNG or JPG image.');
        return;
    }
    if (file.size > 2 * 1048576) {
        clearSignatureUpload();
        showFormError('The signature image is larger than 2 MB. Crop or compress it and try again.');
        return;
    }
    const img = new Image();
    img.onload = function () {
        savedSignature = false;
        signaturePad.clear();
        uploadedSigImg = img;
        drawImageFit(img);
        sigUploadName.textContent = file.name;
        refreshProfileProgress();
    };
    img.onerror = function () { clearSignatureUpload(); showFormError('That signature image could not be read. Try another file.'); };
    img.src = URL.createObjectURL(file);
});

// Draw at the displayed size (and screen density) so the pen follows the finger.
let canvasWidth = 0;
function sizeCanvas() {
    if (!canvas.offsetWidth || canvas.offsetWidth === canvasWidth) { return; }
    canvasWidth = canvas.offsetWidth;
    const ratio = Math.max(window.devicePixelRatio || 1, 1);
    const data  = !savedSignature && !signaturePad.isEmpty() ? signaturePad.toData() : null;
    canvas.width  = canvas.offsetWidth * ratio;
    canvas.height = canvas.offsetHeight * ratio;
    canvas.getContext('2d').scale(ratio, ratio);
    signaturePad.clear();
    if (data) { signaturePad.fromData(data); } else if (uploadedSigImg) { drawImageFit(uploadedSigImg); } else if (savedSignature) { drawSaved(); }
}

function drawSaved() {
<?php if ($has_signature): ?>
    const img = new Image();
    img.onload = function () {
        if (!savedSignature) { return; }
        drawImageFit(img);
    };
    img.src = <?= json_encode(ims_upload_url($employee['signature_path']), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
<?php endif; ?>
}

function clearSignature() {
    savedSignature = false;
    clearSignatureUpload();
    signaturePad.clear();
    document.getElementById('signature_data').value = '';
    refreshProfileProgress();
}

function showFormError(msg) {
    formError.textContent = msg;
    formError.hidden = false;
    formError.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

/* Check signature and upload sizes before anything is sent */
profileForm.addEventListener('submit', function (e) {
    formError.hidden = true;
    const submitting = e.submitter && e.submitter.name === 'submit_profile';

    let total = 0;
    const tooBig = [];
    profileForm.querySelectorAll('input[type=file][data-profile-doc]').forEach(function (input) {
        Array.from(input.files || []).forEach(function (f) {
            total += f.size;
            if (FILE_LIMIT && f.size > FILE_LIMIT) { tooBig.push(input.dataset.profileDoc + ' (' + (f.size / 1048576).toFixed(1) + ' MB)'); }
        });
    });
    if (tooBig.length) {
        e.preventDefault();
        showProfileTab('documents', false);
        showFormError('These files are larger than the ' + (FILE_LIMIT / 1048576).toFixed(0) + ' MB the server accepts: ' + tooBig.join(', ') + '. Compress them and try again.');
        return;
    }
    if (POST_LIMIT && total > POST_LIMIT * 0.95) {
        e.preventDefault();
        showProfileTab('documents', false);
        showFormError('The files you attached add up to ' + (total / 1048576).toFixed(1) + ' MB, but one save can carry at most ' + (POST_LIMIT / 1048576).toFixed(0) + ' MB. Attach some of the files, click Save draft, then attach the rest.');
        return;
    }

    if (uploadedSigImg) {
        document.getElementById('signature_data').value = ''; // the uploaded image is used
    } else if (!savedSignature && !signaturePad.isEmpty()) {
        document.getElementById('signature_data').value = signaturePad.toDataURL();
    } else if (submitting && !savedSignature) {
        e.preventDefault();
        showProfileTab('sign', false);
        showFormError('Please sign in the box above, or upload an image of your signature, before submitting.');
    }
});

window.addEventListener('resize', function () {
    clearTimeout(window.__sigResize);
    window.__sigResize = setTimeout(sizeCanvas, 150);
});

/* -- Browser backup of typed details ----------------------------------
   Kept until a save succeeds, so nothing typed is lost when a save
   never reaches the server (files too large, session expired, network). */
(function () {
    const KEY = 'ims-profile-form-<?= (int)$user_id ?>';
    const SAVED_NOW = <?= $saved_now ? 'true' : 'false' ?>;
    const SERVER_UPDATED = <?= (int)$server_updated ?>;
    const RESTORED_BY_SERVER = <?= $restored_input ? 'true' : 'false' ?>;
    const banner = document.getElementById('profileRestored');
    const fields = Array.from(profileForm.elements).filter(function (el) {
        return el.name && !el.disabled && el.type !== 'file' && el.type !== 'hidden' && el.type !== 'submit' && el.type !== 'button';
    });
    const read = function () { try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return null; } };
    const write = function () {
        const data = {};
        fields.forEach(function (el) { data[el.name] = el.value; });
        try { localStorage.setItem(KEY, JSON.stringify({ at: Date.now(), data: data })); } catch (e) {}
    };

    if (SAVED_NOW) {
        try { localStorage.removeItem(KEY); } catch (e) {}
    } else if (!RESTORED_BY_SERVER) {
        const saved = read();
        // Only put back a copy that is newer than the profile on the server.
        if (saved && saved.data && saved.at > SERVER_UPDATED) {
            let changed = false;
            fields.forEach(function (el) {
                if (Object.prototype.hasOwnProperty.call(saved.data, el.name) && el.value !== saved.data[el.name] && !el.readOnly) {
                    el.value = saved.data[el.name];
                    changed = true;
                }
            });
            if (changed) {
                banner.hidden = false;
                if (typeof toggleDependants === 'function') { toggleDependants(); }
            } else {
                try { localStorage.removeItem(KEY); } catch (e) {}
            }
        }
    }

    document.getElementById('profileDiscard').addEventListener('click', function () {
        try { localStorage.removeItem(KEY); } catch (e) {}
        window.location.href = 'my-profile';
    });
    profileForm.addEventListener('input', write);
    profileForm.addEventListener('change', write);
    profileForm.addEventListener('submit', write);
    if (RESTORED_BY_SERVER) { write(); }
})();

/* -- Tabs, progress and checks -----------------------------------------
   Every tab is part of the one form, so a save always sends all of them. */
(function () {
    const TAB_KEY = 'ims-profile-tab';
    const buttons = Array.from(document.querySelectorAll('[data-mp-tab]'));
    const panelOf = btn => document.getElementById('mp-tab-' + btn.dataset.mpTab);
    const current = () => buttons.findIndex(b => b.classList.contains('active'));
    const back = document.getElementById('mpBack');
    const next = document.getElementById('mpNext');

    function show(key, scroll) {
        const btn = buttons.find(b => b.dataset.mpTab === key);
        if (!btn) return;
        buttons.forEach(b => {
            const on = b === btn;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.tabIndex = on ? 0 : -1;
            panelOf(b).classList.toggle('active', on);
        });
        const i = buttons.indexOf(btn);
        back.disabled = i === 0;
        next.disabled = i === buttons.length - 1;
        btn.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        const shell = document.querySelector('.mp-shell');
        if (scroll && shell.getBoundingClientRect().top < 0) shell.scrollIntoView({ block: 'start' });
        // The signature box has no size while its tab is closed.
        if (key === 'sign') sizeCanvas();
    }
    window.showProfileTab = show;

    const hasSignature = () => savedSignature || uploadedSigImg !== null || !signaturePad.isEmpty();

    function refresh() {
        let total = 0, left = 0;
        buttons.forEach(b => {
            const panel = panelOf(b);
            const isSign = b.dataset.mpTab === 'sign';
            const required = panel.querySelectorAll('[required]').length + (isSign ? 1 : 0);
            const todo = panel.querySelectorAll('input:invalid, select:invalid, textarea:invalid').length + (isSign && !hasSignature() ? 1 : 0);
            total += required;
            left += Math.min(todo, required);
            const state = b.querySelector('[data-mp-state]');
            if (todo) {
                state.innerHTML = '<span class="badge mp-todo">' + todo + '<span class="sr-only"> to do</span></span>';
                state.title = todo + ' to do';
            } else {
                state.innerHTML = '<i class="fas fa-check-circle mp-done" aria-hidden="true"></i><span class="sr-only">complete</span>';
                state.title = 'Complete';
            }
        });
        const bar = document.getElementById('mpProgressBar');
        bar.style.width = (total ? (total - left) / total * 100 : 100) + '%';
        bar.classList.toggle('tone-green', left === 0);
        document.getElementById('mpProgressText').textContent = left ? (total - left) + ' of ' + total : 'All complete';
    }
    window.refreshProfileProgress = refresh;

    buttons.forEach((b, i) => {
        b.addEventListener('click', () => show(b.dataset.mpTab, false));
        b.addEventListener('keydown', e => {
            const to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: buttons.length - 1 }[e.key];
            if (to === undefined) return;
            e.preventDefault();
            const target = buttons[(to + buttons.length) % buttons.length];
            show(target.dataset.mpTab, false);
            target.focus();
        });
    });
    back.addEventListener('click', () => show(buttons[Math.max(0, current() - 1)].dataset.mpTab, true));
    next.addEventListener('click', () => show(buttons[Math.min(buttons.length - 1, current() + 1)].dataset.mpTab, true));

    // The browser cannot point at a field on a closed tab: open its tab first.
    document.getElementById('mpSubmit').addEventListener('click', function (e) {
        formError.hidden = true;
        const bad = profileForm.querySelector('input:invalid, select:invalid, textarea:invalid');
        if (!bad) return;
        e.preventDefault();
        show(bad.closest('.mp-panel').id.replace('mp-tab-', ''), false);
        const label = profileForm.querySelector('label[for="' + bad.id + '"]');
        showFormError((bad.validity.valueMissing ? 'Please complete: ' : 'Please check: ') + (label ? label.textContent.trim() : 'the highlighted field') + '.');
        bad.scrollIntoView({ block: 'center' });
        bad.focus({ preventScroll: true });
        bad.reportValidity();
    });

    profileForm.addEventListener('input', refresh);
    profileForm.addEventListener('change', refresh);
    signaturePad.addEventListener('endStroke', refresh);

    // After a save, come back to the tab the person was on.
    profileForm.addEventListener('submit', function (e) {
        if (e.defaultPrevented) return;
        try { sessionStorage.setItem(TAB_KEY, buttons[current()].dataset.mpTab); } catch (err) {}
    });
    let start = buttons[Math.max(0, current())].dataset.mpTab;
    try {
        const saved = sessionStorage.getItem(TAB_KEY);
        sessionStorage.removeItem(TAB_KEY);
        if (saved && !new URLSearchParams(location.search).has('tab')) start = saved;
    } catch (err) {}
    show(start, false);
    refresh();
})();
</script>

<?php include 'includes/footer.php'; ?>