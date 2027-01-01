<?php
declare(strict_types=1);

/*
| The Internal Discussion box of a refund, purchase request or concept note.
| Only for people fap_can_discuss() lets in: callers check it before printing,
| and finance-approvals.php checks it again when a message is posted.
*/

require_once __DIR__ . '/finance-approvals.php';

/** $back: the page to return to. */
function fap_discussion_html(mysqli $conn, string $type, int $id, int $uid, string $back): string
{
    $e = 'hr_h';
    $all = fap_comments($conn, $type, $id);
    $people = fap_members($conn);
    $subject = fap_subject($conn, $type, $id) ?? [];
    unset($people[$uid], $people[(int)($subject['requester_id'] ?? 0)], $people[(int)($subject['prepared_by'] ?? 0)]);
    $names = array_column($all, 'full_name', 'comment_id');
    ob_start(); ?>
    <style>
    .fin-talk{list-style:none;margin:0 0 20px;padding:0;display:flex;flex-direction:column;gap:12px}
    .fin-talk li{border:1px solid var(--border,#e2e8f0);border-radius:10px;padding:12px 14px}
    .fin-talk li.is-reply{margin-left:min(28px,6vw)}
    .fin-talk-text{white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0}
    .fin-people{display:flex;flex-wrap:wrap;gap:6px 16px}
    .fin-people label{display:inline-flex;gap:6px;align-items:center;font-weight:400;margin:0;text-transform:none;letter-spacing:normal}
    </style>
    <div id="discussion">
        <p class="form-hint"><i class="fas fa-lock" aria-hidden="true"></i> Only the Finance team and the Executive Director can read this. The requester cannot. A message here is not an approval.</p>
        <?php if (!$all): ?><div class="empty-state"><i class="fas fa-comments" aria-hidden="true"></i><p>No messages yet.</p></div><?php endif; ?>
        <ol class="fin-talk">
            <?php foreach ($all as $c): ?>
                <li id="message-<?= (int)$c['comment_id'] ?>"<?= $c['parent_id'] ? ' class="is-reply"' : '' ?>>
                    <strong><?= $e($c['full_name'] ?? 'Former user') ?></strong> <span class="cell-muted">| <?= $e(date('j M Y, H:i', (int)strtotime((string)$c['created_at']))) ?><?= $c['parent_id'] ? ' | reply to ' . $e($names[$c['parent_id']] ?? 'a message') : '' ?></span>
                    <div class="fin-talk-text"><?= $e($c['body']) ?></div>
                    <?php if ($c['mentioned']): ?><div class="cell-muted"><i class="fas fa-at" aria-hidden="true"></i> For <?= $e(implode(', ', $c['mentioned'])) ?></div><?php endif; ?>
                    <?php foreach ($c['files'] as $f): ?><div><a href="finance-file?id=<?= (int)$f['file_id'] ?>" target="_blank" rel="noopener"><i class="fas fa-paperclip" aria-hidden="true"></i> <?= $e($f['original_name']) ?></a></div><?php endforeach; ?>
                    <button type="button" class="btn btn-soft btn-sm" data-fin-reply="<?= (int)$c['comment_id'] ?>" data-name="<?= $e($c['full_name'] ?? '') ?>"><i class="fas fa-reply" aria-hidden="true"></i> Reply</button>
                </li>
            <?php endforeach; ?>
        </ol>
        <form method="POST" action="finance-approvals" enctype="multipart/form-data" id="finTalkForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="comment"><input type="hidden" name="type" value="<?= $e($type) ?>"><input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="back" value="<?= $e($back) ?>"><input type="hidden" name="parent_id" value="">
            <div class="form-group"><label for="finTalkBody">Message <span class="cell-muted" data-fin-to></span></label>
                <textarea class="form-control" id="finTalkBody" name="body" rows="3" maxlength="5000" required placeholder="For example: The hotel invoice is for three nights but the trip was two. Can we confirm?"></textarea></div>
            <?php if ($people): ?><div class="form-group"><span class="detail-label">Ask someone in particular (optional)</span><div class="fin-people">
                <?php foreach ($people as $p): ?><label><input type="checkbox" name="mentions[]" value="<?= $p['user_id'] ?>"> <?= $e($p['full_name']) ?></label><?php endforeach; ?></div></div><?php endif; ?>
            <div class="form-group"><label for="finTalkFiles">Attach files (optional)</label><input class="form-control" type="file" id="finTalkFiles" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png"></div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane" aria-hidden="true"></i> Add message</button>
        </form>
    </div>
    <script>
    document.querySelectorAll('[data-fin-reply]').forEach(function (b) {
        b.addEventListener('click', function () {
            const f = document.getElementById('finTalkForm');
            f.elements.parent_id.value = b.dataset.finReply;
            f.querySelector('[data-fin-to]').textContent = '(reply to ' + b.dataset.name + ')';
            f.elements.body.focus();
        });
    });
    </script>
    <?php return (string)ob_get_clean();
}
