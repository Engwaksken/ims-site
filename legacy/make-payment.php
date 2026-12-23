<?php

$page_title = 'Make Payment';
include 'includes/header.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login");
    exit();
}

$user_id = $_SESSION['user_id'];

// Get payment ID
if (!isset($_GET['payment_id']) || empty($_GET['payment_id'])) {
    $_SESSION['error'] = "Payment ID not provided.";
   // header("Location: my-subscription");
    exit();
}

$payment_id = intval($_GET['payment_id']);

// Get member details
$member_query = "SELECT member_id FROM members WHERE user_id = $user_id";
$member_result = $conn->query($member_query);

if ($member_result->num_rows == 0) {
    $_SESSION['error'] = "Member profile not found.";
    header("Location: my-subscription");
    exit();
}

$member_id = $member_result->fetch_assoc()['member_id'];

// Fetch payment details
$query = "SELECT sp.*, m.membership_number, u.full_name as member_name 
          FROM subscription_payments sp
          LEFT JOIN members m ON sp.member_id = m.member_id
          LEFT JOIN users u ON m.user_id = u.user_id
          WHERE sp.payment_id = $payment_id AND sp.member_id = $member_id";

$result = $conn->query($query);

if ($result->num_rows == 0) {
    $_SESSION['error'] = "Payment not found or access denied.";
    header("Location: my-subscription");
    exit();
}

$payment = $result->fetch_assoc();

// Check if payment is already completed
if ($payment['payment_status'] == 'Paid') {
    $_SESSION['info'] = "This payment has already been completed.";
    header("Location: payment-history");
    exit();
}

require_once __DIR__ . '/includes/payment-details.php';
$payment_details = pmd_get($conn); // set on /payment-details
?>

<style>
/* Make Payment: two-column layout, detail rows, bank details block and receipt drop zone. */
.mp-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; align-items: start; }
.mp-col { display: flex; flex-direction: column; gap: 20px; min-width: 0; }
.mp-rows { display: grid; gap: 10px; }
.mp-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 15px; background: var(--ink-50); border-radius: var(--radius-md); }
.mp-row-label { font-size: 14px; color: var(--ink-300); font-weight: 500; }
.mp-row-value { font-size: 15px; color: var(--ink-900); font-weight: 600; text-align: right; }
.mp-steps ol { margin: 8px 0 0; padding-left: 20px; }
.mp-steps li { margin-bottom: 6px; }
.mp-bank { background: var(--brand-50); border: 1px solid var(--brand-200); border-radius: var(--radius-lg); padding: 6px 20px; }
.mp-bank-item { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 14px 0; border-bottom: 1px solid var(--brand-100); }
.mp-bank-item:last-child { border-bottom: none; }
.mp-bank-label { font-size: 14px; color: var(--ink-300); font-weight: 500; }
.mp-bank-value { display: flex; align-items: center; gap: 10px; font-size: 16px; font-weight: 700; color: var(--ink-900); text-align: right; font-variant-numeric: tabular-nums; }
.mp-mm { background: var(--ink-50); padding: 20px; border-radius: var(--radius-lg); margin-top: 20px; }
.mp-mm-options { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-top: 15px; }
.mp-mm-option { background: var(--surface-card); padding: 20px; border-radius: var(--radius-md); text-align: center; border: 1px solid var(--ink-100); }
.mp-mm-logo { height: 30px; margin-bottom: 10px; }
.mp-mm-number { font-size: 20px; font-weight: 700; color: var(--brand-600); margin-bottom: 10px; }
@media (max-width: 968px) {
    .mp-grid, .mp-mm-options { grid-template-columns: 1fr; }
}
</style>

<div class="page-stack">
<div class="page-hero">
    <div>
        <h1><i class="fas fa-credit-card" aria-hidden="true"></i> Make Payment</h1>
        <p>Complete your subscription payment using the details below.</p>
    </div>
    <div class="hero-actions">
        <a href="my-subscription" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</a>
    </div>
</div>

<!-- Amount summary -->
<div class="stats-grid reports-stats">
    <div class="stat-card">
        <div class="stat-icon bg-green"><i class="fas fa-money-bill-wave" aria-hidden="true"></i></div>
        <div class="stat-info">
            <div class="stat-label">Amount to Pay</div>
            <div class="stat-value"><?php echo format_currency($payment['amount']); ?></div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-blue"><i class="fas fa-file-invoice" aria-hidden="true"></i></div>
        <div class="stat-info">
            <div class="stat-label">Invoice</div>
            <div class="stat-value"><?php echo htmlspecialchars($payment['invoice_number']); ?></div>
        </div>
    </div>
</div>

<!-- Payment Content -->
<div class="mp-grid">
    <!-- Left Column - Payment Details -->
    <div class="mp-col">
        <!-- Payment Information -->
        <div class="card">
            <div class="card-header"><h3><i class="fas fa-info-circle" aria-hidden="true"></i> Payment Information</h3></div>
            <div class="card-body">
                <div class="mp-rows">
                    <div class="mp-row">
                        <span class="mp-row-label">Subscription Plan:</span>
                        <span class="mp-row-value"><?php echo htmlspecialchars($payment['subscription_plan']); ?></span>
                    </div>

                    <div class="mp-row">
                        <span class="mp-row-label">Period:</span>
                        <span class="mp-row-value">
                            <?php echo date('d M', strtotime($payment['payment_period_start'])); ?> -
                            <?php echo date('d M Y', strtotime($payment['payment_period_end'])); ?>
                        </span>
                    </div>

                    <div class="mp-row">
                        <span class="mp-row-label">Member:</span>
                        <span class="mp-row-value"><?php echo htmlspecialchars($payment['member_name']); ?></span>
                    </div>

                    <div class="mp-row">
                        <span class="mp-row-label">Membership #:</span>
                        <span class="mp-row-value"><code><?php echo htmlspecialchars($payment['membership_number']); ?></code></span>
                    </div>

                    <div class="mp-row">
                        <span class="mp-row-label">Status:</span>
                        <span class="mp-row-value">
                            <span class="badge badge-warning"><?php echo $payment['payment_status']; ?></span>
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Payment Instructions -->
        <div class="callout note mp-steps">
            <i class="fas fa-lightbulb" aria-hidden="true"></i>
            <div>
                <strong>Payment Instructions</strong>
                <ol>
                    <li>Use the payment details on this page</li>
                    <li>Use your <strong>Invoice Number (<?php echo $payment['invoice_number']; ?>)</strong> as payment reference</li>
                    <li>After making payment, upload your receipt using the form on this page</li>
                    <li>Our team will verify your payment within 24 hours</li>
                    <li>You will receive a confirmation once payment is verified</li>
                </ol>
            </div>
        </div>
    </div>

    <!-- Right Column - Bank Details & Upload -->
    <div class="mp-col">
        <!-- Bank Details -->
        <div class="card">
            <div class="card-header"><h3><i class="fas fa-university" aria-hidden="true"></i> How to Pay</h3></div>
            <div class="card-body">
                <?= pmd_html($payment_details, 'mp') ?>
            </div>
        </div>

        <!-- Upload Receipt: handled by upload-receipt.php -->
        <div class="card" id="receipt">
            <div class="card-header"><h3><i class="fas fa-upload" aria-hidden="true"></i> Upload Payment Receipt</h3></div>
            <div class="card-body">
                <?php if (!empty($payment['receipt_path'])): ?>
                <div class="alert alert-info">
                    <i class="fas fa-file-circle-check" aria-hidden="true"></i>
                    <span>We have your receipt and will check it. You can send another one to replace it.
                    <a href="<?= htmlspecialchars(ims_upload_url($payment['receipt_path'])) ?>" target="_blank" rel="noopener">View your receipt</a></span>
                </div>
                <?php endif; ?>
                <form method="POST" action="upload-receipt?payment_id=<?= (int)$payment_id ?>" enctype="multipart/form-data" id="uploadForm">
                    <?= csrf_field() ?>
                    <div class="form-group">
                        <label for="receiptFile">Receipt (PDF, JPG or PNG, up to 5 MB)</label>
                        <input type="file" name="receipt" id="receiptFile" class="form-control" accept=".pdf,.jpg,.jpeg,.png" required>
                    </div>
                    <div class="form-group">
                        <label for="payment_method">Payment Method</label>
                        <select name="payment_method" id="payment_method" class="form-control" required>
                            <option value="">Select Payment Method</option>
                            <?php foreach (['Bank Transfer', 'Mobile Money', 'Cash', 'Cheque', 'Card'] as $method): ?>
                            <option value="<?= $method ?>"<?= ($payment['payment_method'] ?? '') === $method ? ' selected' : '' ?>><?= $method ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="payment_date">Payment Date</label>
                        <input type="date" name="payment_date" id="payment_date" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars((string)($payment['payment_date'] ?? '') ?: date('Y-m-d')) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="payment_reference">Transaction ID or Reference</label>
                        <input type="text" name="payment_reference" id="payment_reference" class="form-control" maxlength="100" value="<?= htmlspecialchars((string)($payment['payment_reference'] ?? '')) ?>" required>
                        <small class="form-hint">You will find it on your receipt or payment message</small>
                    </div>
                    <div class="form-group">
                        <label for="notes">Notes (optional)</label>
                        <textarea name="notes" id="notes" class="form-control" rows="3"><?= htmlspecialchars((string)($payment['notes'] ?? '')) ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-success btn-block"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send receipt</button>
                </form>
            </div>
        </div>
    </div>
</div>

</div><!-- /.page-stack -->

<?php include 'includes/footer.php'; ?>

<script>
// Say so straight away when the file is too large
const receiptFile = document.getElementById('receiptFile');
receiptFile.addEventListener('change', function() {
    const tooLarge = this.files[0] && this.files[0].size > 5 * 1024 * 1024;
    this.setCustomValidity(tooLarge ? 'Please choose a file of up to 5 MB.' : '');
    if (tooLarge) { this.reportValidity(); }
});

// Copy to clipboard
function copyToClipboard(text, button) {
    navigator.clipboard.writeText(text).then(function() {
        const originalHTML = button.innerHTML;
        button.innerHTML = '<i class="fas fa-check"></i> Copied!';
        setTimeout(function() {
            button.innerHTML = originalHTML;
        }, 2000);
    }).catch(function(err) {
        alert('Failed to copy: ' + err);
    });
}

// One receipt per tap
document.getElementById('uploadForm').addEventListener('submit', function() {
    const btn = this.querySelector('button[type="submit"]');
    btn.disabled = true;
    setTimeout(function() { btn.disabled = false; }, 8000);
});
</script>