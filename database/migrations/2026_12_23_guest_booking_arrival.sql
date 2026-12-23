-- When a guest signed in at the door (also added when staff open /guest-bookings).
ALTER TABLE guest_bookings ADD COLUMN arrived_at DATETIME NULL;
