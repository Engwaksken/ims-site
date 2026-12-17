-- Events: refugee status (1 = yes, 0 = no, NULL = not asked) on registrations.
-- The code also adds this column lazily (includes/event-links.php).
ALTER TABLE event_registrations
    ADD COLUMN is_refugee TINYINT(1) NULL DEFAULT NULL;
