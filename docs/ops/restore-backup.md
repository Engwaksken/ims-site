# Restoring the IMS from a backup

You need:

1. The newest database backup: `backup_DATE.sql.gz.enc` (or `.sql.gz` if no passphrase was set), from the administrators only Google Drive folder or `legacy/exports/` on the server.
2. The backup passphrase in use on that date. It is kept outside the IMS. Nobody can open an encrypted backup without it.
3. The `IMS Files` folder from the same Drive folder.
4. A copy of the server's `.env` file. It is not in any backup. Without its `APP_KEY` (or `DATA_ENCRYPTION_KEY`) the site still works, but the Google, email and AI keys have to be entered again.
5. The code, from the GitHub repository.

## Steps

1. Put the code on the server, run `composer install`, and put `.env` in place with the database details of the new server.
2. Open the backup (it asks for the passphrase). On Windows, use Git Bash:

   ```
   openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -md sha256 -in backup_DATE.sql.gz.enc -out backup_DATE.sql.gz
   ```

   "bad decrypt" means the wrong passphrase or a damaged file.
3. Check and unpack it: `gzip -t backup_DATE.sql.gz && gunzip backup_DATE.sql.gz`
4. Import it into an empty database: `mysql -u USER -p DATABASE < backup_DATE.sql`
5. Download `IMS Files` and copy its folders back:
   - `legacy/uploads` to `legacy/uploads`
   - `public/uploads` to `public/uploads`
   - `webroot/uploads`, if there is one, to `uploads` in the web root
6. Sign in, open a document, a voucher attachment and a signed file, then create a new backup under Settings > Backup.

## Practice

Do this on a spare database every three months. A backup that was never restored is not proven. Never practise on the live database.
