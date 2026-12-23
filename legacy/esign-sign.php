<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| E-Signatures: signing page for people outside the IMS
|--------------------------------------------------------------------------
| esign-sign?t=<personal token>  (no login)
|
| The token is emailed to one external recipient when it is their turn (and
| again on a reminder or when the document is completed); only its SHA-256
| is stored and a new one replaces the old. It lets that person view the
| document, sign or decline while it is their turn, and download the signed
| copy once everyone has signed. Workflow: includes/esign.php.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/esign.php';

header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store');

$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$ready = isset($conn) && $conn instanceof mysqli && esg_ensure_schema($conn);
$found = $ready ? esg_by_token($conn, $token) : null;
$self = 'esign-sign?t=' . rawurlencode($token);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page and try again.');
    }
    if (!$found) {
        header('Location: ' . $self, true, 303);
        exit;
    }
    $envelope = $found['envelope'];
    $me = $found['recipient'];
    $current = esg_current($found['recipients']);
    $isTurn = $envelope['status'] === 'In Progress' && $current && (int)$current['recipient_id'] === (int)$me['recipient_id'];
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'send_code') {
        $result = esg_otp_send($conn, $envelope, $me);
    } elseif ($action === 'verify_code') {
        $result = esg_otp_verify($conn, $envelope, $me, (string)($_POST['code'] ?? ''));
        if (!$result['ok']) {
            $_SESSION['esign_code_sent'] = true;   // keep the code box open
        }
    } elseif (!esg_otp_verified($me)) {
        $result = ['ok' => false, 'message' => 'Confirm the code we email you before signing.'];
    } elseif (!$isTurn) {
        $result = ['ok' => false, 'message' => 'This document is no longer waiting for you.'];
    } elseif ($action === 'sign') {
        $signature = esg_read_signature($conn, 0);
        $result = is_string($signature)
            ? ['ok' => false, 'message' => $signature]
            : esg_record_signature($conn, $envelope, $found['recipients'], $current, null, $signature, (string)($_POST['comments'] ?? ''));
    } elseif ($action === 'decline') {
        $result = esg_record_decline($conn, $envelope, $current, null, (string)($_POST['reason'] ?? ''));
    } else {
        $result = ['ok' => false, 'message' => 'Unknown action.'];
    }
    if ($action === 'send_code') {
        $_SESSION['esign_code_sent'] = true;
    }
    $_SESSION['esign_flash'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: ' . $self, true, 303);
    exit;
}

$flash = $_SESSION['esign_flash'] ?? null;
unset($_SESSION['esign_flash']);

$brand = function_exists('ims_brand') ? ims_brand() : ['name' => 'IMS', 'logo' => '', 'favicon' => '', 'theme' => []];
$viewer = null;
$state = 'invalid';
if ($found) {
    $envelope = $found['envelope'];
    $me = $found['recipient'];
    $current = esg_current($found['recipients']);
    $isTurn = $envelope['status'] === 'In Progress' && $current && (int)$current['recipient_id'] === (int)$me['recipient_id'];
    $state = $isTurn ? 'sign' : match (true) {
        $envelope['status'] === 'Completed' => 'completed',
        $me['status'] === 'Waiting' => 'invalid',      // not their turn yet (should not happen)
        $me['status'] === 'Declined' => 'declined',
        default => 'signed',
    };

    // Nothing is shown (not even the document) until the email code is confirmed.
    $codeSent = !empty($_SESSION['esign_code_sent']);
    unset($_SESSION['esign_code_sent']);
    if ($state !== 'invalid' && !esg_otp_verified($me)) {
        $state = 'verify';
        $codeSent = $codeSent || (!empty($me['otp_hash']) && (int)strtotime((string)$me['otp_expires']) > time());
    }

    if (!in_array($state, ['invalid', 'verify'], true)) {
        $palette = ['#2563eb', '#d97706', '#059669', '#db2777', '#7c3aed', '#0891b2', '#dc2626', '#65a30d', '#ea580c', '#4f46e5'];
        $rcp = [];
        $signatures = [];
        foreach ($found['recipients'] as $i => $r) {
            $rid = (int)$r['recipient_id'];
            $rcp[] = [
                'id' => $rid,
                'name' => (string)$r['full_name'],
                'role' => (string)$r['role'],
                'order' => (int)$r['sign_order'],
                'status' => (string)$r['status'],
                'color' => $palette[$i % count($palette)],
                'date' => $r['signed_at'] && $r['status'] === 'Signed' ? date('j M Y', (int)strtotime((string)$r['signed_at'])) : '',
            ];
            if ($r['status'] === 'Signed') {
                $signatures[$rid] = pva_data_uri($r['signature'] ?? null, $r['signature_mime'] ?? null);
            }
        }
        $showFinal = $state === 'completed' && !empty($envelope['final_name']);
        $viewer = [
            'mode' => $state === 'sign' ? 'sign' : 'view',
            'pdfUrl' => 'esign-file?t=' . rawurlencode($token) . '&type=' . ($showFinal ? 'final' : 'original'),
            'overlay' => !$showFinal,
            'recipients' => $rcp,
            'fields' => array_map(static fn($f) => [
                'recipient_id' => (int)$f['recipient_id'],
                'page' => (int)$f['page'],
                'kind' => (string)$f['kind'],
                'x' => (float)$f['pos_x'],
                'y' => (float)$f['pos_y'],
                'w' => (float)$f['width'],
                'h' => (float)$f['height'],
            ], esg_fields($conn, (int)$envelope['envelope_id'])),
            'signatures' => (object)$signatures,
            'me' => $state === 'sign' ? (int)$me['recipient_id'] : 0,
            'myName' => (string)$me['full_name'],
            'today' => date('j M Y'),
        ];
    }
}

$cssVersion = @filemtime(dirname(__DIR__) . '/public/css/esign.css') ?: 1;
$jsVersion = @filemtime(dirname(__DIR__) . '/public/js/esign.js') ?: 1;
$fileLink = static fn(string $type): string => 'esign-file?t=' . rawurlencode($token) . '&type=' . $type . '&download=1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="same-origin">
    <title><?= esg_h($found ? $found['envelope']['title'] : 'Signing link') ?> - <?= esg_h($brand['name']) ?></title>
    <?php if (!empty($brand['favicon'])): ?><link rel="icon" href="<?= esg_h($brand['favicon']) ?>"><?php endif; ?>
    <link rel="stylesheet" href="css/style.css">
    <?= function_exists('ims_theme_style_tag') && !empty($brand['theme']) ? ims_theme_style_tag($brand['theme']) : '' ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="css/esign.css?v=<?= (int)$cssVersion ?>">
</head>
<body class="esg-public">
<header class="esg-public-bar">
    <?php if (!empty($brand['logo'])): ?><img src="<?= esg_h($brand['logo']) ?>" alt="<?= esg_h($brand['name']) ?>" onerror="this.style.display='none'"><?php endif; ?>
    <strong><?= esg_h($brand['name']) ?></strong>
    <span class="cell-muted">Electronic signature</span>
</header>

<main class="esg-public-main page-stack">
    <?php if ($flash): ?>
        <div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'danger' ?>" role="status"><?= esg_h($flash['message']) ?></div>
    <?php endif; ?>

<?php if ($state === 'invalid'): ?>
    <div class="card"><div class="card-body esg-public-msg">
        <i class="fas fa-link-slash" aria-hidden="true"></i>
        <h1>This signing link is not valid</h1>
        <p>It may have expired, been replaced by a newer link, or the request was withdrawn. Ask the sender to send you a new link.</p>
    </div></div>
<?php elseif ($state === 'verify'):
    $env = $found['envelope'];
?>
    <div class="card esg-verify">
        <div class="card-body">
            <div class="esg-verify-head">
                <span class="esg-summary-icon" aria-hidden="true"><i class="fas fa-shield-halved"></i></span>
                <div>
                    <h1>Confirm it's you</h1>
                    <p><?= esg_h($env['sender_name']) ?> sent you <strong><?= esg_h($env['title']) ?></strong>. To protect the document, we email a one-time code to
                        <strong><?= esg_h(esg_mask_email((string)$me['email'])) ?></strong> before you can open it.</p>
                </div>
            </div>

            <?php if ($codeSent): ?>
                <form method="POST" action="esign-sign" class="esg-verify-form" autocomplete="off">
                    <?= csrf_field() ?>
                    <input type="hidden" name="t" value="<?= esg_h($token) ?>">
                    <input type="hidden" name="action" value="verify_code">
                    <label for="esgCode">6-digit code</label>
                    <input id="esgCode" name="code" class="form-control esg-code-input" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7"
                           autocomplete="one-time-code" required autofocus placeholder="000000">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-unlock" aria-hidden="true"></i> Confirm and open</button>
                </form>
            <?php endif; ?>

            <form method="POST" action="esign-sign" class="esg-verify-resend">
                <?= csrf_field() ?>
                <input type="hidden" name="t" value="<?= esg_h($token) ?>">
                <input type="hidden" name="action" value="send_code">
                <?php if ($codeSent): ?>
                    <span class="cell-muted">Didn't get it? Check your spam folder, or</span>
                    <button type="submit" class="btn btn-soft btn-sm"><i class="fas fa-rotate" aria-hidden="true"></i> Send a new code</button>
                <?php else: ?>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-envelope" aria-hidden="true"></i> Email me a code</button>
                <?php endif; ?>
            </form>
            <p class="form-hint">The code expires after <?= (int)(ESG_OTP_TTL / 60) ?> minutes. If this is not your email address, do not continue; contact <?= esg_h($env['sender_name']) ?>.</p>
        </div>
    </div>
<?php else:
    $env = $found['envelope'];
    $eid = (int)$env['envelope_id'];
?>
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-file-signature" aria-hidden="true"></i> <?= esg_h($env['title']) ?></h1>
            <p><?= esg_h($env['sender_name']) ?> sent this document<?= $state === 'sign' ? ' for you to ' . ($me['role'] === 'Approver' ? 'approve' : 'sign') : '' ?>. <span class="cell-muted"><?= esg_h(esg_ref($eid)) ?></span></p>
        </div>
    </div>

    <div class="esg-layout">
        <div class="esg-main">
            <div class="esg-pages" id="esgPages" aria-live="polite">
                <div class="esg-loading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Loading document...</div>
            </div>
        </div>
        <aside class="esg-side">
            <?php if (trim((string)$env['message']) !== ''): ?>
                <div class="card"><div class="card-body"><div class="esg-message"><?= nl2br(esg_h($env['message'])) ?></div></div></div>
            <?php endif; ?>

            <?php if ($state === 'sign'): ?>
                <div class="card esg-sign-card" id="esgSignCard">
                    <div class="card-header"><h3><i class="fas fa-pen-nib" aria-hidden="true"></i> Your <?= $me['role'] === 'Approver' ? 'approval' : 'signature' ?>, <?= esg_h($me['full_name']) ?></h3></div>
                    <div class="card-body">
                        <form method="POST" action="esign-sign" enctype="multipart/form-data" id="esgSignForm"
                              data-confirm-title="<?= $me['role'] === 'Approver' ? 'Approve and sign' : 'Sign' ?> &quot;<?= esg_h($env['title']) ?>&quot;?"
                              data-confirm="Your signature will be added to the document and <?= esg_h($env['sender_name']) ?> will be notified. You will receive the completed copy by email."
                              data-confirm-ok="<?= $me['role'] === 'Approver' ? 'Approve and sign' : 'Sign' ?>" data-confirm-icon="fa-signature">
                            <?= csrf_field() ?>
                            <input type="hidden" name="t" value="<?= esg_h($token) ?>">
                            <input type="hidden" name="action" value="sign">
                            <div class="esg-sign-box" data-sign-box data-profile="">
                                <img class="esg-signed-img" data-sign-preview alt="Your signature" style="display:none">
                                <canvas class="esg-sign-canvas" width="440" height="130" data-sign-canvas aria-label="Draw your signature" style="display:none"></canvas>
                                <input type="hidden" name="signature_data" data-sign-value>
                                <input type="hidden" name="use_profile_signature" value="0" data-sign-use-profile>
                                <div class="esg-sign-tools">
                                    <button type="button" hidden data-sign-profile></button>
                                    <button type="button" class="btn btn-sm btn-secondary" data-sign-draw><i class="fas fa-pen" aria-hidden="true"></i> Draw</button>
                                    <button type="button" class="btn btn-sm btn-secondary" data-sign-clear><i class="fas fa-eraser" aria-hidden="true"></i> Clear</button>
                                </div>
                                <input type="file" class="form-control form-control-sm" name="signature_file" accept="image/png,image/jpeg" data-sign-file aria-label="Upload signature image">
                                <span class="form-hint" data-sign-hint></span>
                            </div>
                            <div class="form-group">
                                <label for="esgComments">Comment (optional)</label>
                                <textarea id="esgComments" name="comments" class="form-control" rows="2" maxlength="1000"></textarea>
                            </div>
                            <label class="esg-consent">
                                <input type="checkbox" name="consent" value="1" required>
                                <span>I am <?= esg_h($me['full_name']) ?> and I agree that my electronic signature is the legal equivalent of my handwritten signature on this document.</span>
                            </label>
                            <p class="form-hint" id="esgSignStatus" aria-live="polite"></p>
                            <button type="submit" class="btn btn-primary btn-block"><i class="fas fa-check" aria-hidden="true"></i> <?= $me['role'] === 'Approver' ? 'Approve and sign' : 'Sign' ?></button>
                        </form>
                        <details class="esg-decline">
                            <summary>Decline and return to sender</summary>
                            <form method="POST" action="esign-sign" data-confirm-title="Decline and return to <?= esg_h($env['sender_name']) ?>?" data-confirm="The signing stops here and <?= esg_h($env['sender_name']) ?> gets your reason so they can correct it." data-confirm-ok="Decline &amp; return" data-confirm-tone="danger">
                                <?= csrf_field() ?>
                                <input type="hidden" name="t" value="<?= esg_h($token) ?>">
                                <input type="hidden" name="action" value="decline">
                                <label for="esgReason" class="sr-only">Reason</label>
                                <textarea id="esgReason" name="reason" class="form-control" rows="3" maxlength="1000" required placeholder="What needs to change?"></textarea>
                                <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-rotate-left" aria-hidden="true"></i> Decline &amp; return</button>
                            </form>
                        </details>
                    </div>
                </div>
            <?php else: ?>
                <div class="card"><div class="card-body">
                    <?php if ($state === 'completed'): ?>
                        <p><span class="badge badge-success">Completed</span> Everyone has signed.</p>
                        <div class="esg-actions">
                            <?php if (!empty($env['final_name'])): ?>
                                <a class="btn btn-primary btn-sm" href="<?= esg_h($fileLink('final')) ?>"><i class="fas fa-download" aria-hidden="true"></i> Signed PDF</a>
                            <?php else: ?>
                                <a class="btn btn-primary btn-sm" href="<?= esg_h($fileLink('original')) ?>"><i class="fas fa-download" aria-hidden="true"></i> Document</a>
                            <?php endif; ?>
                            <?php if (!empty($env['certificate_name'])): ?>
                                <a class="btn btn-secondary btn-sm" href="<?= esg_h($fileLink('certificate')) ?>"><i class="fas fa-certificate" aria-hidden="true"></i> Certificate</a>
                            <?php endif; ?>
                        </div>
                    <?php elseif ($state === 'declined'): ?>
                        <p><span class="badge badge-danger">Declined</span> You returned this document to <?= esg_h($env['sender_name']) ?>.</p>
                    <?php else: ?>
                        <p><span class="badge badge-success">Signed</span> Thank you. You will receive the completed document by email once everyone has signed.</p>
                    <?php endif; ?>
                </div></div>
            <?php endif; ?>
        </aside>
    </div>

    <script>window.ESIGN = <?= json_encode($viewer, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" integrity="sha384-/1qUCSGwTur9vjf/z9lmu/eCUYbpOTgSjmpbMQZ1/CtX2v/WcAIKqRv+U1DUCG6e" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    <script src="js/esign.js?v=<?= (int)$jsVersion ?>"></script>
<?php endif; ?>
</main>
</body>
</html>
