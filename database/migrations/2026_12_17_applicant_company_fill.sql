-- ============================================================================
-- IMS: participant company from the application's startup name
-- ============================================================================
-- Marks the applications already used, so a company staff clear stays clear.
-- The code also adds this column lazily (apt_fill_companies). Run once; skip
-- if it exists.
-- ============================================================================

ALTER TABLE applicant_participants ADD COLUMN company_checked TINYINT(1) NOT NULL DEFAULT 0;
