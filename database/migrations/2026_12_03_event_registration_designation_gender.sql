-- Events: designation and gender captured on the public registration form,
-- shown on the event attendance report (#, Name, Designation, Organisation,
-- Gender, PWD, Contact, Signature).
-- The code also adds these columns lazily (includes/event-links.php).

ALTER TABLE event_registrations
    ADD COLUMN designation VARCHAR(150) NULL,
    ADD COLUMN gender VARCHAR(20) NULL;
