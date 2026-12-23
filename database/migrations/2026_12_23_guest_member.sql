-- The hub member a guest became (also added when staff open /guest-bookings).
ALTER TABLE guest_accounts ADD COLUMN member_id INT NULL;
