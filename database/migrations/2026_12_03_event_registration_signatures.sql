-- Events: hand-drawn participant signature (finger, stylus or mouse)
-- captured on the public event registration form.
-- The code also adds these columns lazily (includes/event-links.php).
-- Files are stored in legacy/uploads/event_signatures/{event_id}/ and are
-- served to staff only through download-file.php.

ALTER TABLE event_registrations
    ADD COLUMN signature_path VARCHAR(255) NULL,
    ADD COLUMN signature_method VARCHAR(20) NULL,
    ADD COLUMN signed_at DATETIME NULL;
