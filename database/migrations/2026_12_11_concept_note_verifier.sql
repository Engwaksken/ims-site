-- Concept notes flow 2 (2026-12-11): Reviewer -> Verifier -> Approver -> Authoriser.
-- legacy/includes/activity-requests.php (aer_ensure_schema) adds these columns on
-- first use too; this file is for running ahead of the deploy.
-- Existing rows keep flow = 1 and finish on the old order
-- (Review -> Authorisation -> Approval).
ALTER TABLE activity_event_requests ADD COLUMN verifier_id INT NOT NULL DEFAULT 0;
ALTER TABLE activity_event_requests ADD COLUMN flow TINYINT NOT NULL DEFAULT 1;
