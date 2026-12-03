-- Events: participants confirm attendance by scanning the event QR code a
-- second time at the end of the event (event-register.php).
-- The code also adds this column lazily (includes/event-links.php).

ALTER TABLE event_registrations
    ADD COLUMN attendance_confirmed_at DATETIME NULL;
