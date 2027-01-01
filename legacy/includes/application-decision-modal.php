<?php
declare(strict_types=1);
/*
| Asks for the comment that goes with a decision on one application.
| Include once on a page; buttons call askDecision(applicationId, 'Shortlisted').
| The server refuses a decision without a comment as well (app_decision_comment()).
*/
require_once __DIR__ . '/application-statuses.php';
?>
<div id="decisionModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="decisionTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="decisionTitle">Change status</h3>
            <button type="button" class="modal-close" onclick="closeModal('decisionModal')" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="POST" action="review-application-process">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change_status">
            <input type="hidden" name="application_id" id="decisionApp" value="">
            <input type="hidden" name="status" id="decisionStatus" value="">
            <div class="modal-body">
                <p>This is an internal decision. The applicant is not told, and keeps seeing "Under Review" until an approved communication is released.</p>
                <div class="form-group">
                    <label class="form-label required" for="decisionComment">Comment</label>
                    <textarea id="decisionComment" name="comments" class="form-control" rows="4" required minlength="<?= APP_COMMENT_MIN ?>" maxlength="2000" placeholder="Why did you decide this?"></textarea>
                    <small class="form-hint">At least <?= APP_COMMENT_MIN ?> characters. It is kept in the status history with your name.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('decisionModal')">Cancel</button>
                <button type="submit" class="btn btn-primary" id="decisionSubmit">Save</button>
            </div>
        </form>
    </div>
</div>
<script>
window.askDecision = function (id, status) {
    var verb = { Shortlisted: 'Shortlist', Waitlisted: 'Waitlist', Accepted: 'Accept' }[status] || 'Change status to ' + status;
    document.getElementById('decisionApp').value = id;
    document.getElementById('decisionStatus').value = status;
    document.getElementById('decisionComment').value = '';
    document.getElementById('decisionTitle').textContent = verb + ' application #' + id;
    document.getElementById('decisionSubmit').textContent = verb;
    openModal('decisionModal');
    setTimeout(function () { document.getElementById('decisionComment').focus(); }, 50);
};
</script>
