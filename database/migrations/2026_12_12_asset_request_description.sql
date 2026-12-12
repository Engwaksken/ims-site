-- Optional item description on asset requests. Also added on first use by
-- legacy/includes/asset-request-description.php.

ALTER TABLE asset_requests ADD COLUMN IF NOT EXISTS item_description TEXT NULL AFTER asset_name;
