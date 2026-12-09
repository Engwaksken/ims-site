-- Events: registration settings per event (events.php form).
--   registration_audience  who may register: comma list of staff, member,
--                          participant, startup, guest; NULL = everyone.
--   registration_mode      'register' (default) = registering books a place,
--                          attendance is confirmed by a QR scan;
--                          'attend' = registering on the event day marks
--                          the person Attended (sign-in sheet).
--   attendance_confirm     'entry' (default) = the QR scan at the entrance
--                          confirms attendance; 'exit' = scan again at the end.
-- The code also adds these columns lazily (includes/event-links.php).

ALTER TABLE hub_events
    ADD COLUMN registration_audience VARCHAR(100) NULL,
    ADD COLUMN registration_mode VARCHAR(20) NULL,
    ADD COLUMN attendance_confirm VARCHAR(10) NULL;
