# Hayat Gallery Café — Version 1.2.3

A bilingual, brand-led café website with an independent online menu and an admin dashboard.

## Site structure
- Cinematic home page with hero image/video, slideshow and restrained brand grid.
- Combined story-and-experience section with a compact three-image gallery positioned left of the copy on desktop.
- Concise menu feature with a full-width animated grid backdrop.
- Compact footer linking to Home, Gallery and Menu.
- Independent menu with a sticky horizontal category rail and editorial product cards on desktop.
- Mobile menu with a single-column product list, image, name, description and price.
- Direct QR entry to `/#/menu`.

The duplicate “A closer look” section and the “Visit” section were removed from the home page and navigation.

## Quick preview
Open `START-HERE.fa.html` or these standalone previews:
- `design-preview/homepage.html`
- `design-preview/menu.html`
- `design-preview/mobile-home-test.html`
- `design-preview/mobile-test.html`

## Run the interactive app
Requires Node.js 20.19 or newer:

```bash
npm install
npm run dev
```

After the first install, keep the generated `package-lock.json` and use `npm ci` for repeatable installs. To expose the dev server on your local network:

```bash
npm run dev -- --host 0.0.0.0
```

Vite prints the local URL. Main routes:
- `http://localhost:5173/#/home`
- `http://localhost:5173/#/menu`
- `http://localhost:5173/#/admin`

### Run the full local stack
The interactive application requires PHP 8.3+ and MariaDB 10.6+. React calls the same-origin `/api/v1` API; menu data and administrator sessions are not stored in browser `localStorage`.

1. Create a MariaDB database and a development database user.
2. Copy `backend/config/application.example.php` to `backend/config/local.php` and configure the database connection.
3. Create the machine key for automatic update/restore snapshots, then apply migrations and create the first administrator:

```bash
php backend/bin/create-backup-key.php
php backend/bin/migrate.php
php backend/bin/create-admin.php
```

4. Start the local PHP API:

```bash
php -S 127.0.0.1:8080 backend/public/api/index.php
```

5. In another terminal, configure the Vite proxy and start React:

```bash
cp .env.example .env.local
npm run dev
```

`API_PROXY_TARGET` is only the local development proxy target and is not exposed to browser code. On the host, React and PHP API are served from the same domain under `public_html`.

On a fresh installation, the public menu remains empty until an administrator creates content and publishes the first snapshot.

Build and preview:

```bash
npm run build
npm run preview
```

### Automated GitHub Releases

The `.github/workflows/release.yml` workflow runs only when a version tag prefixed with `v` is pushed, for example:

```bash
git tag v1.2.4
git push origin v1.2.4
```

The tag must point to a commit reachable from `main`; the workflow checks this before building. After the frontend build, PHP lint, backend tests, API integration and full backup/restore integration tests pass, it creates an install package, an update package, a signed manifest and a detached signature. The install package contains the complete deployable layout for `public_html`. The update package is restricted to application files and migrations; it does not replace `uploads/`, `storage/` or `config/local.php`.

Configure the GitHub Actions secret `RELEASE_SIGNING_PRIVATE_KEY` before publishing releases. The local private key is stored at `.local-secrets/release-private.pem` and must never be committed or included in an archive. With GitHub CLI:

```bash
gh secret set RELEASE_SIGNING_PRIVATE_KEY < .local-secrets/release-private.pem
```

The trusted public key is `backend/config/release-public.pem` and is bundled with the application. From the admin panel, a signed release can be checked, staged and installed. Before replacing files or running migrations, the updater creates a machine-encrypted full snapshot; a failed installation automatically restores both files and MariaDB. The release history retains the snapshots required for later rollback.

Routes:
- `/#/home`
- `/#/menu`
- `/#/admin`

## Admin dashboard
Includes product/category management, prices and availability, local media uploads, visual design settings, light/dark palettes, typography, layout, Draft, publishing and immutable revision history. The System panel also supports signed software updates, rollback, and complete site/database backups. Manual backups are encrypted as `.hpb` files using a passphrase; the server does not store that passphrase. The host-local database configuration and machine key are deliberately excluded from downloadable backups and preserved during restore.

## Backend configuration
The backend uses PHP 8.3+, PDO and MariaDB 10.6+. Database credentials belong only in `backend/config/local.php`; do not commit this file or include it in release archives. UI fonts are bundled locally through Fontsource, so the browser does not request Google Fonts. `supabase/schema.sql` is retained as historical reference only and is not used by the current application.

## Version 1.2.0
- Removed the duplicate “A closer look” and “Visit” sections and their navigation links.
- Fixed configurable title line breaks. Newlines and textual `<br>` tags are rendered as actual line breaks without injecting HTML.
- Improved text contrast in light and dark themes.
- Added a restrained clay accent for typographic highlights while retaining the brand’s green palette.
- Migrates only untouched legacy defaults and preserves user-customized design values.

## Validation
Run `npm run build` for the frontend and `php backend/tests/run.php` for backend foundation, security and API validation. MariaDB integration tests require a disposable test database. After building the release package and creating the local backup machine key, run `php backend/tests/run-api-integration.php`, `php backend/tests/run-backup-integration.php` and `php backend/tests/run-update-installation-integration.php` with `DB_*` environment variables pointing only to that test database.


## Version 1.2.3 changes
- The “Explore Hayat” hero control is a functional glass button that scrolls to the combined story/gallery section.
- The Persian “View menu” CTA arrow points left.
- Story and experience are combined; the gallery is a compact three-image composition.
- The home menu feature uses shorter copy and a full-section, softly animated grid.
- The static home preview has been updated to match the app.


Version 1.2.3 fixes the hero controls and their click targets, makes the language switch fit the home header, adds an arrow/keyboard/swipe-enabled multi-image gallery lightbox, and replaces the oversized side-only menu intro tile with a compact full-width animated grid.
