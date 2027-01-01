-- Concept notes: add the Verifier's step to the two lists made by 2026_10_24_activity_event_requests.sql.
-- Only adds a value. The page does the same by itself on first use. Skip it when the values are already there.
ALTER TABLE activity_event_requests MODIFY COLUMN status ENUM('Supervisor Review','Procurement Review','Finance Review','Director Approval','Approved','Returned','Rejected','Verification') NOT NULL DEFAULT 'Supervisor Review';
ALTER TABLE activity_event_request_reviews MODIFY COLUMN stage ENUM('Supervisor','Procurement','Finance','Director','Verifier') NOT NULL;
