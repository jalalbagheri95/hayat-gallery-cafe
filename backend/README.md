# Hayat Gallery Café Backend

Backend is being implemented for PHP 8.3+ and MariaDB 10.6+. The application uses a small PSR-4-style autoloader and PDO; Composer is not required for the current foundation.

## Local configuration

Copy `config/application.example.php` to `config/local.php` and set the local MariaDB connection values. `config/local.php` is ignored by Git and must never be included in a Release package.

```bash
cp backend/config/application.example.php backend/config/local.php
```

The file must return the same nested array structure as the example. Environment variables `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `APP_ENV` and `APP_DEBUG` can provide defaults; values in `local.php` override them.

Create the separate machine key used only for automatic pre-update/pre-restore backups. It is stored in `config/backup-key.php`, ignored by Git and protected by the config directory rules:

```bash
php backend/bin/create-backup-key.php
```

Do not delete this file after setup. It is intentionally excluded from downloadable application backups and should be preserved through server-level backup procedures.

Set `app.environment` to `development` for local HTTP work. Production administrator sessions require HTTPS. Session cookies are HttpOnly and SameSite=Lax, with idle and absolute expiration.

## Database migrations

Run migrations from the repository root:

```bash
php backend/bin/migrate.php
```

After migrations have completed, create the first administrator from a terminal:

```bash
php backend/bin/create-admin.php
```

The command prompts for an email, display name and a password of at least 12 characters. It hashes the password with Argon2id when available (otherwise PHP's default algorithm). It does not create a public setup endpoint.

The runner creates `schema_migrations`, validates the filename and SHA-256 checksum of each migration, and applies pending migrations in lexical order. A migration left in `running` or `failed` state blocks later migrations. Because MariaDB DDL can implicitly commit, failed migrations require manual review and recovery; the runner does not claim transactional rollback of DDL.

## API development server

```bash
php -S 127.0.0.1:8081 -t backend/public/api backend/public/api/index.php
```

Health endpoint:

```text
GET http://127.0.0.1:8081/api/v1/health
```

It returns `200` only when the database is available and `system_state` is initialized. The response includes the installed application and Schema versions. A missing or unavailable database returns a structured `503` without exposing credentials or connection details.

Authentication endpoints are `GET /api/v1/auth/csrf`, `POST /api/v1/auth/login`, `GET /api/v1/auth/me`, `POST /api/v1/auth/logout` and `POST /api/v1/auth/password`. Mutating endpoints require the `X-CSRF-Token` header. Login failures are rate-limited per account and per account/IP pair.

Menu endpoints currently include `GET /api/v1/menu` (published snapshot only), `GET /api/v1/admin/draft`, category and product CRUD under `/api/v1/admin/categories` and `/api/v1/admin/products`, product/category move actions, bulk price adjustment, and `GET/PUT /api/v1/admin/settings`. `POST /api/v1/admin/draft/import` replaces Draft atomically from a validated JSON snapshot. Media endpoints are `GET/POST /api/v1/admin/media` and `DELETE /api/v1/admin/media/{id}`. Publishing endpoints are `POST /api/v1/admin/publish`, `GET /api/v1/admin/revisions`, `GET /api/v1/admin/revisions/{id}` and `POST /api/v1/admin/revisions/{id}/restore`. System endpoints include `GET /api/v1/admin/system`, `GET /api/v1/admin/system/updates`, `GET /api/v1/admin/system/releases`, `POST /api/v1/admin/system/update/check` and `POST /api/v1/admin/system/update/stage`. Install and rollback routes are present but intentionally return `503` until the full backup provider is connected in Sprint 9. Every admin endpoint requires an active administrator session; every write also requires CSRF. Publish, Restore and Import require `expected_draft_version`; Publish also requires `expected_revision_id` (null before the first publication). Draft changes increment a database-backed version, and stale operations return `409 Conflict`.

Uploads are stored under `uploads/images|videos|fonts/YYYY/MM/` with UUID filenames. Allowed formats and limits are: JPEG/PNG/WebP/AVIF up to 5 MB; MP4/WebM up to 50 MB; WOFF/WOFF2/TTF/OTF up to 2 MB. The server detects content with `fileinfo`, validates image dimensions/signatures, and ignores the client-provided MIME and extension. `uploads/.htaccess` disables directory listing and denies script execution. Deleted media records are soft-deleted; file bytes are retained for published snapshots and historical revisions.

The hosting PHP configuration must permit uploads up to 50 MB. Recommended minimums are `file_uploads=On`, `upload_max_filesize=50M`, `post_max_size=60M`, `max_input_time=120`, and a writable upload temporary directory. These values must be confirmed in cPanel for the selected PHP 8.3+ runtime.

The release updater needs either the PHP cURL extension or `allow_url_fopen=On` to download signed release assets over HTTPS. TLS certificate and hostname verification remain enabled. Full backup/restore uses PHP ZIP and OpenSSL support; passphrase-protected `.hpb` files are separate from the machine-key-protected rollback snapshots.

## Tests and lint

```bash
find backend -type f -name '*.php' -print0 | xargs -0 -n1 php -l
php backend/tests/run.php
```

Database integration tests require a disposable MariaDB 10.6+ database. Never point test commands at a live database.

The repeatable full API integration suite requires a fresh empty test database whose name contains `test`:

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=hayat_api_test DB_USERNAME=hayat_test DB_PASSWORD='...' APP_ENV=development php backend/bin/migrate.php
DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=hayat_api_test DB_USERNAME=hayat_test DB_PASSWORD='...' APP_ENV=development php backend/tests/run-api-integration.php
```

The integration script creates a temporary administrator and test records. Use a new disposable database for each run and drop it afterward if the evidence is no longer needed.

## Deployment layout

The Release builder maps the Backend into `public_html`: `backend/public/api/` becomes `public_html/api/`; `backend/app/` becomes `public_html/app/`; `backend/config/application.example.php` and `release-public.pem` become `public_html/config/`; `backend/bin/` becomes `public_html/bin/`; and `backend/database/migrations/` becomes `public_html/database/migrations/`. Root `.htaccess`, `api/.htaccess`, and the private-directory rules are included in the Install Package. `uploads/` and `storage/` receive deny/execute restrictions and writable subdirectories. The Update Package deliberately excludes root `.htaccess`, `bin/`, `uploads/`, `storage/` and `config/local.php`.

Build signed packages locally after `npm run build` with `RELEASE_TAG=vX.Y.Z npm run package:release`. The script requires PHP ZIP support. It writes artifacts to the ignored `release-output/` directory. The GitHub workflow signs the manifest using the `RELEASE_SIGNING_PRIVATE_KEY` secret and verifies it against `config/release-public.pem` before publishing.

Validate an update archive with:

```bash
php backend/bin/validate-update-archive.php release-output/hayat-gallery-cafe-update-vX.Y.Z.zip
```
