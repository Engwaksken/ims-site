-- Activity/event requests: the preparer chooses the Reviewer, Authoriser and Approver.
-- legacy/includes/activity-requests.php (aer_ensure_schema) also adds these on first use.
-- 0 = request created before this change: the stage falls back to the old role groups.
ALTER TABLE activity_event_requests
  ADD COLUMN reviewer_id INT NOT NULL DEFAULT 0,
  ADD COLUMN authoriser_id INT NOT NULL DEFAULT 0,
  ADD COLUMN approver_id INT NOT NULL DEFAULT 0;
