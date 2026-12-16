-- ============================================================================
-- IMS: link event registrations to the staff user who registered
-- ============================================================================
-- Staff who pick their name on /event-register are now linked by user_id, so
-- their name on attendance sheets follows the user record when an admin
-- corrects it (legacy/includes/event-people-sync.php). The code also adds
-- this column lazily (ev_links_ensure_schema). Run once; skip if it exists.
-- ============================================================================

ALTER TABLE event_registrations ADD COLUMN user_id INT NULL;
