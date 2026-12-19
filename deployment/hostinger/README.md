# Hostinger deployment package

This deployment package is designed for a Hostinger account where WordPress must remain at the domain root and Education ERP runs under `/ERP`.

## Files produced by the GitHub Actions workflow

- `hostinger-files.zip` — contains only two top-level folders: `ERP/` (public web files) and `ERP_Private/` (the complete private PHP application).
- `education_erp_install.sql` — a phpMyAdmin-compatible fresh-install database dump generated from every numbered migration, with the exact migration checksums registered. This keeps later migration checks consistent.

The SQL file is for a **new, empty database only**. Do not import it into an existing ERP database. For an already migrated database, deploy the files only and retain the current database.

## Deployment steps

1. Back up the existing WordPress site and any existing ERP files/database.
2. Download the two workflow artifacts from the latest successful **Build Hostinger upload and database package** run.
3. In Hostinger File Manager, open `public_html`. Upload and extract `hostinger-files.zip` there. It creates/updates only `ERP` and `ERP_Private`; it does not contain or replace WordPress files.
4. Keep the private application directory at `public_html/ERP_Private` and the public entry point/assets at `public_html/ERP`. The package includes access-denial rules in `ERP_Private/.htaccess`.
5. For a brand-new database only: create an empty MariaDB 10.11+ database and user in hPanel, open that database in phpMyAdmin, and import `education_erp_install.sql`.
6. Configure `ERP_Private/.env` with the hosting database credentials and:
   - `APP_ENV=production`
   - `APP_DEBUG=false`
   - `APP_URL=https://YOUR-DOMAIN/ERP`
   - a unique random `APP_KEY`
   - `INSTALLER_ENABLED=true` until first administrator setup is complete
   - `SESSION_SECURE_COOKIE=true` when HTTPS is enabled
7. Set `.env` permissions to owner-only (normally `600`). Never upload a real `.env` from a development machine or commit secrets.
8. Visit `https://YOUR-DOMAIN/ERP/`. If the imported database has migrations but no tenant or users, the home page opens the one-time administrator setup form. Set the password in that browser form; no SSH password command or default password is used.
9. After setup, sign in with organization code `NAVYUG`, username `admin`, and the password you just chose.

## Important notes

- The one-time browser step is necessary because a secure administrator password must be chosen privately. The SQL dump never contains a public/default administrator password.
- Do not run the old `/install` wizard against an imported database.
- Do not re-import the SQL file into a database that already contains tables or school data.
- Do not move, delete, or overwrite WordPress files.
- If the database is already migrated (as on the current Navyug staging deployment), skip the SQL import and deploy only the application files. The setup form will use the existing migrated schema.
- If the setup form does not appear, verify the `.env` database connection and `INSTALLER_ENABLED=true`; do not delete `.env` or the migration registry.
