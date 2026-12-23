<?php
declare(strict_types=1);

/*
 * "Asset requests" tab of Procurement (manage_procurement.php), formerly the
 * separate My Asset Requests page. Staff see and change their own requests;
 * people who manage assets ($canAssets) see everyone's and issue or reject.
 *
 * Expects: $canAssets, $currentUserId, $assetData (getMyRequestsPageData()),
 * $assetCategories, $availableAssets.
 */

/** One-off helper: query string of the asset tab with some values changed. */
$assetUrl = static fn(array $change = []): string => 'manage_procurement?' . http_build_query(array_filter(
    array_merge([
        'tab' => 'assets',
        'search' => $assetData['search'],
        'mine' => $assetData['mine'] ? '1' : '',
    ], $change),
    static fn($v): bool => $v !== '' && $v !== null
));
$assetBadge = static fn(string $status): string => match ($status) {
    'Approved' => 'badge-approved',
    'Issued'   => 'badge-issued',
    'Rejected' => 'badge-rejected',
    'Returned' => 'badge-returned',
    default    => 'badge-pending',
};
?>
<form method="GET" action="manage_procurement" class="filters-bar" role="search" aria-label="Filter asset requests">
    <input type="hidden" name="tab" value="assets">
    <input type="text" name="search" class="form-control filters-grow" aria-label="Search asset requests"
           placeholder="Search item, <?= $canAssets ? 'staff, ' : '' ?>status, urgency or reason..." value="<?= e($assetData['search']) ?>">
    <?php if ($canAssets): ?>
        <select name="mine" class="form-control" aria-label="Whose requests">
            <option value="">Everyone&rsquo;s requests</option>
            <option value="1"<?= $assetData['mine'] ? ' selected' : '' ?>>My requests only</option>
        </select>
    <?php endif; ?>
    <button class="btn btn-dark"><i class="fas fa-search" aria-hidden="true"></i> Search</button>
    <a href="manage_procurement?tab=assets" class="btn btn-gray"><i class="fas fa-rotate-left" aria-hidden="true"></i> Reset</a>
    <a href="<?= e($assetUrl(['export' => 'pdf'])) ?>" class="btn btn-gray"><i class="fas fa-file-pdf" aria-hidden="true"></i> Export PDF</a>
</form>

<?php if ($assetData['review'] > 0): ?>
    <p class="note">Showing one request. <a href="manage_procurement?tab=assets">Show all asset requests</a></p>
<?php endif; ?>

<div class="table-responsive">
    <table class="table table-stack">
        <thead>
            <tr>
                <th>Item</th>
                <?php if ($canAssets): ?><th>Requested by</th><?php endif; ?>
                <th>Reason</th>
                <th>Urgency</th>
                <th>Status</th>
                <th>Asset given</th>
                <th>Requested</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$assetData['requests']): ?>
            <tr><td colspan="<?= $canAssets ? 8 : 7 ?>">
                <div class="empty-state"><i class="fas fa-laptop" aria-hidden="true"></i>
                    <p><?= $assetData['review'] > 0 ? 'This request no longer exists.' : ($assetData['search'] !== '' ? 'No asset requests match your search.' : ($canAssets && !$assetData['mine'] ? 'No asset requests yet.' : 'You have not requested any assets yet.')) ?></p>
                </div>
            </td></tr>
        <?php endif; ?>
        <?php foreach ($assetData['requests'] as $r):
            $mine = (int)$r['staff_id'] === $currentUserId;
            $canChange = $mine && in_array($r['status'], ['Pending', 'Rejected'], true);
            $canReview = $canAssets && $r['status'] === 'Pending';
            ?>
            <tr>
                <td data-label="Item"><div>
                    <strong><?= e($r['asset_name']) ?></strong>
                    <div class="note">REQ-<?= str_pad((string)$r['request_id'], 5, '0', STR_PAD_LEFT) ?> | <?= e($r['category_name'] ?? 'No category') ?></div>
                    <?php if (trim((string)($r['item_description'] ?? '')) !== ''): ?>
                        <div><?= nl2br(e($r['item_description'])) ?></div>
                    <?php endif; ?>
                </div></td>
                <?php if ($canAssets): ?><td data-label="Requested by"><?= e($r['staff_name'] ?? '-') ?></td><?php endif; ?>
                <td data-label="Reason"><div><?= nl2br(e($r['request_reason'])) ?></div></td>
                <td data-label="Urgency"><?= e($r['urgency_level']) ?></td>
                <td data-label="Status"><div>
                    <span class="badge <?= $assetBadge((string)$r['status']) ?>"><?= e($r['status']) ?></span>
                    <?php if (!empty($r['approval_notes'])): ?>
                        <div class="note"><?= nl2br(e($r['approval_notes'])) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($r['approved_by_name'])): ?>
                        <div class="note">By <?= e($r['approved_by_name']) ?><?= !empty($r['approved_at']) ? ', ' . e(nbi_date((string)$r['approved_at'], 'd M Y')) : '' ?></div>
                    <?php endif; ?>
                </div></td>
                <td data-label="Asset given"><div>
                    <?php if (!empty($r['assigned_asset'])): ?>
                        <strong><?= e($r['assigned_asset']) ?></strong>
                        <div class="note"><?= e($r['asset_code'] ?? '') ?></div>
                    <?php else: ?><span class="note">None yet</span><?php endif; ?>
                </div></td>
                <td data-label="Requested"><?= e(nbi_date((string)($r['requested_at'] ?? ''), 'd M Y')) ?></td>
                <td data-label="Actions"><div class="actions">
                    <?php if ($canReview): ?>
                        <button type="button" class="btn btn-sm btn-green" data-asset-review="<?= (int)$r['request_id'] ?>"
                                data-who="<?= e($r['staff_name'] ?? '') ?>" data-item="<?= e($r['asset_name']) ?>" data-description="<?= e($r['item_description'] ?? '') ?>">
                            <i class="fas fa-check-circle" aria-hidden="true"></i> Review
                        </button>
                    <?php endif; ?>
                    <?php if ($canChange): ?>
                        <button type="button" class="btn btn-sm btn-gray" title="Edit" aria-label="Edit request for <?= e($r['asset_name']) ?>"
                                data-asset-edit="<?= e((string)json_encode([
                                    'request_id' => (int)$r['request_id'],
                                    'asset_name' => $r['asset_name'],
                                    'category_id' => $r['category_id'],
                                    'urgency_level' => $r['urgency_level'],
                                    'item_description' => $r['item_description'] ?? '',
                                    'request_reason' => $r['request_reason'],
                                ])) ?>">
                            <i class="fas fa-edit" aria-hidden="true"></i>
                        </button>
                        <form method="POST" action="manage_procurement" style="display:contents" data-confirm="Cancel your request for this item? It is removed from the list." data-confirm-title="Cancel request" data-confirm-ok="Cancel request" data-confirm-danger>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="asset_cancel">
                            <input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>">
                            <button class="btn btn-sm btn-red" title="Cancel request" aria-label="Cancel request for <?= e($r['asset_name']) ?>"><i class="fas fa-times-circle" aria-hidden="true"></i></button>
                        </form>
                    <?php endif; ?>
                    <?php if (!$canReview && !$canChange): ?><span class="note">No action needed</span><?php endif; ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php if ($assetData['totalPages'] > 1): ?>
    <div class="modal-actions" style="justify-content:center">
        <?php if ($assetData['page'] > 1): ?>
            <a class="btn btn-gray" href="<?= e($assetUrl(['page' => $assetData['page'] - 1])) ?>"><i class="fas fa-chevron-left" aria-hidden="true"></i> Previous</a>
        <?php endif; ?>
        <span class="note">Page <?= (int)$assetData['page'] ?> of <?= (int)$assetData['totalPages'] ?></span>
        <?php if ($assetData['page'] < $assetData['totalPages']): ?>
            <a class="btn btn-gray" href="<?= e($assetUrl(['page' => $assetData['page'] + 1])) ?>">Next <i class="fas fa-chevron-right" aria-hidden="true"></i></a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- Request an asset / edit a request -->
<div class="modal" id="assetRequestModal" role="dialog" aria-modal="true" aria-labelledby="assetRequestTitle">
    <div class="modal-card modal-sm">
        <div class="modal-head">
            <h3 id="assetRequestTitle">Request an asset</h3>
            <button type="button" class="modal-close" onclick="closeModal('assetRequestModal')" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" action="manage_procurement" id="assetRequestForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="asset_request">
                <input type="hidden" name="request_id" value="">
                <p class="note">For equipment to use at work, such as a laptop or a chair. To have something bought, use New purchase request.</p>
                <div class="form-grid">
                    <div class="form-group full">
                        <label class="form-label" for="ar_name">Item *</label>
                        <input type="text" name="asset_name" id="ar_name" class="form-control" maxlength="255" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="ar_category">Category *</label>
                        <select name="category_id" id="ar_category" class="form-control" required>
                            <option value="">Select category</option>
                            <?php foreach ($assetCategories as $c): ?>
                                <option value="<?= (int)$c['category_id'] ?>"><?= e($c['category_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="ar_urgency">Urgency</label>
                        <select name="urgency_level" id="ar_urgency" class="form-control">
                            <option>Low</option>
                            <option selected>Medium</option>
                            <option>High</option>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label class="form-label" for="ar_description">Item description (optional)</label>
                        <textarea name="item_description" id="ar_description" class="form-control" maxlength="5000" placeholder="For example size, colour, model or specifications"></textarea>
                    </div>
                    <div class="form-group full">
                        <label class="form-label" for="ar_reason">Why do you need it? *</label>
                        <textarea name="request_reason" id="ar_reason" class="form-control" required></textarea>
                    </div>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-gray" onclick="closeModal('assetRequestModal')">Cancel</button>
                    <button type="submit" class="btn btn-dark"><i class="fas fa-paper-plane" aria-hidden="true"></i> <span data-submit-label>Send request</span></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($canAssets): ?>
<!-- Issue or reject a request -->
<div class="modal" id="assetReviewModal" role="dialog" aria-modal="true" aria-labelledby="assetReviewTitle">
    <div class="modal-card modal-sm">
        <div class="modal-head">
            <h3 id="assetReviewTitle">Review asset request</h3>
            <button type="button" class="modal-close" onclick="closeModal('assetReviewModal')" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" action="manage_procurement" id="assetReviewForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="process_request">
                <input type="hidden" name="request_id" value="">
                <p><strong data-who></strong> asked for <strong data-item></strong>.</p>
                <p class="note" data-description style="white-space:pre-line" hidden></p>
                <div class="form-group">
                    <label class="form-label" for="rv_decision">Decision</label>
                    <select name="decision" id="rv_decision" class="form-control">
                        <option value="Approved">Approve and give an asset</option>
                        <option value="Rejected">Reject</option>
                    </select>
                </div>
                <div class="form-group" id="rv_asset_group">
                    <label class="form-label" for="rv_asset">Asset to give *</label>
                    <select name="asset_id" id="rv_asset" class="form-control" required>
                        <option value="">Select an available asset</option>
                        <?php foreach ($availableAssets as $a): ?>
                            <option value="<?= (int)$a['asset_id'] ?>"><?= e($a['asset_code'] . ' - ' . $a['asset_name'] . ' (' . ($a['category_name'] ?? '-') . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!$availableAssets): ?><p class="form-hint">No asset is available now. Add one under Assets, or reject with a reason.</p><?php endif; ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="rv_notes"><span id="rv_notes_label">Comment (optional)</span></label>
                    <textarea name="approval_notes" id="rv_notes" class="form-control"></textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-gray" onclick="closeModal('assetReviewModal')">Cancel</button>
                    <button type="submit" class="btn btn-dark">Save decision</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    const form = document.getElementById('assetRequestForm');
    const openRequest = function (data) {
        form.reset();
        form.elements.action.value = data ? 'asset_update' : 'asset_request';
        form.elements.request_id.value = data ? data.request_id : '';
        document.getElementById('assetRequestTitle').textContent = data ? 'Edit asset request' : 'Request an asset';
        form.querySelector('[data-submit-label]').textContent = data ? 'Save and resend' : 'Send request';
        if (data) ['asset_name', 'category_id', 'urgency_level', 'item_description', 'request_reason'].forEach(function (n) { form.elements[n].value = data[n] || ''; });
        openModal('assetRequestModal');
        form.elements.asset_name.focus();
    };
    const review = document.getElementById('assetReviewForm');
    const syncDecision = function () {
        const reject = review.elements.decision.value === 'Rejected';
        document.getElementById('rv_asset_group').style.display = reject ? 'none' : '';
        review.elements.asset_id.required = !reject;
        review.elements.approval_notes.required = reject;
        document.getElementById('rv_notes_label').textContent = reject ? 'Reason for rejecting *' : 'Comment (optional)';
    };
    if (review) review.elements.decision.addEventListener('change', syncDecision);

    document.addEventListener('click', function (ev) {
        if (ev.target.closest('[data-asset-new]')) return openRequest(null);
        const edit = ev.target.closest('[data-asset-edit]');
        if (edit) return openRequest(JSON.parse(edit.dataset.assetEdit));
        const btn = ev.target.closest('[data-asset-review]');
        if (btn && review) {
            review.reset();
            review.elements.request_id.value = btn.dataset.assetReview;
            review.querySelector('[data-who]').textContent = btn.dataset.who;
            review.querySelector('[data-item]').textContent = btn.dataset.item;
            const about = review.querySelector('[data-description]');
            about.textContent = btn.dataset.description;
            about.hidden = btn.dataset.description === '';
            syncDecision();
            openModal('assetReviewModal');
        }
    });
    <?php if ($assetData['review'] > 0): ?>
    document.addEventListener('DOMContentLoaded', function () {
        const btn = document.querySelector('[data-asset-review="<?= (int)$assetData['review'] ?>"]');
        if (btn) btn.click();   // already decided: no button, the row shows the answer
    });
    <?php endif; ?>
})();
</script>
