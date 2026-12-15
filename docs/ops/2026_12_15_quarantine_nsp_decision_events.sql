-- OPERATIONAL, NOT A MIGRATION. Run only with authorisation, on the live database,
-- after deploying the application-comms safeguards.
--
-- Before this change, every status change queued an NSP status event, including
-- outcomes (Shortlisted/Waitlisted/Accepted/Selected/Rejected). Any such event still
-- unsent would disclose an unreleased outcome to the NSP platform. This quarantines
-- them (marks them dead with a reason). Nothing is deleted, other event types are
-- untouched, and nothing is replayed.

-- 1. Preview what would be quarantined.
SELECT event_id, type, created_at, attempts,
       JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data.status')) AS status
FROM nsp_outbox
WHERE sent_at IS NULL AND dead_at IS NULL
  AND type = 'ims.application.status_changed.v1'
  AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data.status'))) IN ('shortlisted','waitlisted','accepted','selected','rejected');

-- 2. Quarantine them.
UPDATE nsp_outbox
SET dead_at = NOW(), last_error = 'Quarantined 2026-12-15: outcome not released to applicant'
WHERE sent_at IS NULL AND dead_at IS NULL
  AND type = 'ims.application.status_changed.v1'
  AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data.status'))) IN ('shortlisted','waitlisted','accepted','selected','rejected');
