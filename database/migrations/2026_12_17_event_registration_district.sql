-- Events: district / location of the attendee (NULL = not given).
-- The code also adds this column lazily (includes/event-links.php).
ALTER TABLE event_registrations
    ADD COLUMN district VARCHAR(100) NULL;
