# Deploying DOCheck! on Render with PostgreSQL

This version supports **PostgreSQL in production** and retains SQLite support for local development. Render's Blueprint creates a Docker web service and a managed PostgreSQL database.

## 1. Before deployment

1. Upload the contents of this folder to a GitHub repository (the `Dockerfile` and `render.yaml` must be at the repository root).
2. In Render, choose **New + → Blueprint** and select the repository.
3. Review the services before applying. The Blueprint requests a Starter web service and a `basic-256mb` PostgreSQL database; these are paid resources. Confirm current pricing in your Render dashboard before creating them.
4. Supply `BOOTSTRAP_ADMIN_EMAIL` and `BOOTSTRAP_ADMIN_PASSWORD` when prompted. Use a unique password of at least 16 characters.
5. Supply `GEMINI_API_KEY` only if you want the Gemini chatbot integration. It can remain unset if you do not use Gemini.
6. After the first deployment, update `DOCK_BASE_URL` to the exact service URL and redeploy.

The Blueprint sets `DB_DRIVER=pgsql` and maps `DATABASE_URL` to the database's connection string. The app uses PDO PostgreSQL (`pdo_pgsql`). Do not set `DOCK_DB` on the Render PostgreSQL service.

## 2. Environment variables and keys

Render generates `SECRET_KEY` and `DATA_KEY`. Keep secure offline backups of both values. **Never rotate `DATA_KEY` after records have been encrypted** unless you first perform a planned data re-encryption migration; otherwise existing encrypted patient fields cannot be decrypted. Keep `SECRET_KEY` stable too, because it signs password-reset tokens and is used as a fallback input for encryption when no explicit `DATA_KEY` exists.

`SEED_DEMO_DOCTORS` is set to `false` in the production Blueprint. Do not turn it on for real operations because the generated doctor roster is demonstration data.

## 3. SQLite to PostgreSQL migration (existing installation only)

The app does not automatically copy a SQLite file into PostgreSQL. If you already have a SQLite database containing records, make a backup and run the migration utility once from a trusted machine with PHP PDO SQLite and PDO PostgreSQL extensions enabled.

1. Create the Render PostgreSQL database and copy its **External Database URL** for use from your computer. Do not publish it or commit it to Git.
2. Download a backup copy of the existing `docheck.sqlite` file from the persistent disk. Do not run migration against the only copy.
3. Ensure the destination database is fresh. The script refuses to migrate if application tables (other than the standard RHU units created during initialization) already contain records.
4. **Use the same `DATA_KEY` and `SECRET_KEY` values as the SQLite installation.** Set these exact old values in the Render environment before migrating. The copy preserves already-encrypted values; different keys make those fields unreadable.
5. In a private terminal, run:

```sh
DB_DRIVER=pgsql \
DATABASE_URL='postgresql://USER:PASSWORD@HOST:PORT/DATABASE' \
SOURCE_SQLITE='/absolute/path/to/docheck.sqlite' \
SECRET_KEY='THE_EXISTING_SECRET_KEY' \
DATA_KEY='THE_EXISTING_DATA_KEY' \
SEED_DEMO_DOCTORS=false \
php tools/migrate-sqlite-to-postgres.php
```

Unset `BOOTSTRAP_ADMIN_*`, `CREATE_ADMIN_*`, `RECOVER_*`, and `SEED_DEMO_DOCTORS` during migration so startup provisioning does not add unrelated records. The migration copies all application tables and preserves numeric IDs; it leaves the source SQLite file unchanged. Verify row counts and test login, patient lookup, registration approvals, check-up history, schedules, YAKAP records, audit logs and knowledge-base entries before switching users over.

If your current SQLite database is only inside a Render Free service, it may already have been erased on restart/redeploy. Confirm you have a valid SQLite backup before proceeding.

## 4. Local development with SQLite

SQLite remains the default when `DATABASE_URL` and `DB_DRIVER` are not set. Local development can continue using `DOCK_DB` or `DOCK_DATA_DIR` as before. Set `DB_DRIVER=sqlite` explicitly if your local shell also has a PostgreSQL `DATABASE_URL` set.

## 5. Health check and smoke tests

After deployment, open `/healthz`; it should return `ok`. Then test:

- Admin login and staff account creation
- Patient registration request and staff approval
- Patient search and patient-number assignment
- Check-up history and encrypted sensitive fields
- Doctor creation and schedule updates
- YAKAP registration and admin statistics
- Password reset / recovery flow
- Chatbot behavior with and without the Gemini API key
- Authorization: patient accounts must not access staff/admin API routes

## 6. Privacy and production operations

This software handles sensitive health and identity information. Before using real patient data, the RHU should review its lawful basis, privacy notice and consent flow, user access policies, audit review process, retention schedule, backup encryption, restoration procedure, incident response, vendor/hosting arrangements and applicable Philippine Data Privacy Act obligations. Use least-privilege accounts and restrict database network access. Configure and test managed database backups; do not treat a successful deployment as a substitute for restore testing.
