-- ============================================================================
-- IMS: participant company (optional)
-- ============================================================================
-- The code also adds this column lazily when /participants opens or a
-- participant is saved (pti_company_ready). Run once; skip if it exists.
-- ============================================================================

ALTER TABLE beneficiaries ADD COLUMN company VARCHAR(150) NULL DEFAULT NULL;
