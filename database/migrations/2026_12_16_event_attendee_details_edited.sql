-- ============================================================================
-- IMS: staff corrections to attendee details on the attendance sheet
-- ============================================================================
-- Set when staff fix an attendee's name / contact / gender etc. from the
-- Edit Attendee form on /event-attendance. The automatic name refresh from
-- user / participant records skips these rows (event-people-sync.php).
-- The code also adds this column lazily (ev_links_ensure_schema). Run once;
-- skip if it exists.
-- ============================================================================

ALTER TABLE event_registrations ADD COLUMN details_edited_at DATETIME NULL;
