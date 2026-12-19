-- 2026-12-19: partner logos on project / program PDF reports, and the
-- YSA-Create attendance layout. The pages also add these columns themselves
-- (pl_ensure_schema in legacy/includes/partner-logos.php and
-- ev_links_ensure_schema in legacy/includes/event-links.php) when the DB user
-- may ALTER tables; run this where it may not.

-- Partner logo (public/uploads/partner-logos/<32 hex>.<ext>).
ALTER TABLE partners ADD COLUMN IF NOT EXISTS logo VARCHAR(255) NULL;

-- Where each partner's logo goes on the project's / program's PDFs:
-- header_right, header_left, footer_left, footer_center, footer_right, hidden.
ALTER TABLE project_partners ADD COLUMN IF NOT EXISTS pdf_position VARCHAR(20) NULL;
ALTER TABLE project_partners ADD COLUMN IF NOT EXISTS sort_order INT NOT NULL DEFAULT 0;
ALTER TABLE program_partners ADD COLUMN IF NOT EXISTS pdf_position VARCHAR(20) NULL;
ALTER TABLE program_partners ADD COLUMN IF NOT EXISTS sort_order INT NOT NULL DEFAULT 0;

-- Attendance form per event: NULL = automatic (YSA-Create when the event, its
-- project or its program is named YSA), 'standard' or 'ysa'.
ALTER TABLE hub_events ADD COLUMN IF NOT EXISTS attendance_layout VARCHAR(20) NULL;
-- YSA-Create: "Name of your Company that you are planning to start".
ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS planned_company VARCHAR(255) NULL;
