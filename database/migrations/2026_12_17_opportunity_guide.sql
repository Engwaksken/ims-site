-- ============================================================================
-- IMS: guide link on application opportunities
-- ============================================================================
-- Shown embedded after Required Documents on the Details step of
-- /submit-application. The code also adds these columns lazily when an
-- opportunity is saved (opp_guide_ensure_schema). Run once; skip if they exist.
-- ============================================================================

ALTER TABLE application_opportunities ADD COLUMN guide_heading VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE application_opportunities ADD COLUMN guide_url VARCHAR(2048) NULL DEFAULT NULL;
