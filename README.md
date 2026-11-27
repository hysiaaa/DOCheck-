# DOCheck! — PHP deployment package (Render)

## Important database note

This uploaded PHP edition currently uses **SQLite**, not PostgreSQL. The `app/bootstrap.php` connection opens `PDO('sqlite:...')`, and `database/schema.sql` contains SQLite-specific SQL (`PRAGMA`, `AUTOINCREMENT`, `INSERT OR IGNORE`). Adding a Render PostgreSQL database or setting `DATABASE_URL` will **not** make this version use PostgreSQL. Do not deploy it against PostgreSQL until the database layer and SQL statements have been migrated and tested.

To make the current SQLite edition usable on Render, this package includes a Dockerfile and `render.yaml` configured with a persistent Render disk at `/var/data`. This prevents the SQLite database, signing secret, and PHP sessions from being lost on normal redeploys. It is a single-instance deployment; SQLite plus a Render disk is not a horizontally scalable architecture.

## Deploy the current SQLite edition on Render

1. Extract this project and push the contents of `DOCCHECK/DOCheck-Desktop-PHP-SQLite/` to a GitHub repository.
2. In Render, choose **New → Blueprint**, connect the repository, and let Render read `render.yaml`.
3. Set `BOOTSTRAP_ADMIN_EMAIL` and `BOOTSTRAP_ADMIN_PASSWORD` in the service environment. Use a valid email and a unique password of at least 16 characters. These are used only to create the first admin when the database is initialized. Do not put secrets in Git.
4. Set `DOCK_BASE_URL` to the deployed HTTPS URL (for example, `https://your-service.onrender.com`).
5. Deploy. Open the service URL and sign in with the bootstrap admin account.
6. After the administrator is created, remove the two `BOOTSTRAP_ADMIN_*` variables from Render. Keep the persistent disk attached.

The included service uses a persistent disk and therefore requires a paid Render service/disk plan. Do not scale this service to multiple instances. Back up `/var/data/docheck.sqlite` regularly; a disk is persistence, not a backup.

## If PostgreSQL is mandatory

Use a Render PostgreSQL database, then migrate this project before deploying:

- Replace the SQLite-only `db()` connection with PDO PostgreSQL using Render's **Internal Database URL** (or `DATABASE_URL` supplied by Render).
- Convert `database/schema.sql` to PostgreSQL DDL. The existing `PRAGMA` statements and `INTEGER PRIMARY KEY AUTOINCREMENT` definitions are not PostgreSQL syntax.
- Replace `INSERT OR IGNORE` with `INSERT ... ON CONFLICT (...) DO NOTHING`.
- Update insert-ID handling to use `RETURNING id`; `PDO::lastInsertId()` is not a safe drop-in replacement for the current SQLite usage.
- Add PostgreSQL-compatible schema migrations and test every API route, registration, login, staff/admin CRUD, scheduling, and recovery flow against a real PostgreSQL instance.

The repository contains `reference/original-app.py.txt`, which includes the earlier Flask/PostgreSQL implementation. It is useful as a migration reference, but it does not make the current PHP files PostgreSQL-compatible.

## Local development (SQLite)

Requirements: PHP 8.1+ with `pdo_sqlite`.

```bash
php -S 127.0.0.1:8000 -t public public/router.php
```

Open `http://127.0.0.1:8000`. The database is created automatically at `database/docheck.sqlite` unless `DOCK_DB` is set.

## Environment variables

- `DOCK_TIMEZONE=Asia/Manila`
- `DOCK_BASE_URL=https://your-service.onrender.com`
- `BOOTSTRAP_ADMIN_EMAIL` and `BOOTSTRAP_ADMIN_PASSWORD` for initial administrator creation
- `AI_PROVIDER` and the matching API key, if enabling the optional chatbot AI
- `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASSWORD`, `SMTP_FROM` for email password resets

Never commit `.env`, database files, signing secrets, API keys, or real patient information.

## Verification performed on this package

All PHP source files passed `php -l` syntax checks. This is a syntax check only, not a full end-to-end test of authentication, database operations, email, or chatbot integrations.
