# Hayat Gallery Café

**Current version: `v1.3.0`**

**A bilingual, brand-led café website with an independent online menu and an administrative dashboard.**

<p align="center">
  <a href="https://jalalbagheri95.github.io/hayat-gallery-cafe/">Live preview &amp; interactive demo</a> ·
  <a href="https://jalalbagheri95.github.io/hayat-gallery-cafe/#/home">Website preview</a> ·
  <a href="https://jalalbagheri95.github.io/hayat-gallery-cafe/#/menu">Online menu preview</a> ·
  <a href="https://github.com/jalalbagheri95/hayat-gallery-cafe/releases/latest">Latest release</a> ·
  <a href="CHANGELOG.md">Changelog</a> ·
  <a href="README.fa.md">راهنمای فارسی</a>
</p>

[![Deploy demo](https://github.com/jalalbagheri95/hayat-gallery-cafe/actions/workflows/demo-pages.yml/badge.svg)](https://github.com/jalalbagheri95/hayat-gallery-cafe/actions/workflows/demo-pages.yml)
[![Build release](https://github.com/jalalbagheri95/hayat-gallery-cafe/actions/workflows/release.yml/badge.svg?branch=v1.3.0)](https://github.com/jalalbagheri95/hayat-gallery-cafe/actions/runs/53028591911)
[![Latest release](https://img.shields.io/badge/release-v1.3.0-blue)](https://github.com/jalalbagheri95/hayat-gallery-cafe/releases/tag/v1.3.0)

## Overview

Hayat Gallery Café combines a visual café website, a QR-friendly online menu, and a self-hosted admin panel. The public website supports Persian and English. Administrators manage menu content, media, visual settings and publishing from the dashboard.

## Preview and live demo

- **[Open the demo](https://jalalbagheri95.github.io/hayat-gallery-cafe/)** — explore the complete interactive application without an account.
- **[Preview the public website](https://jalalbagheri95.github.io/hayat-gallery-cafe/#/home)** — open the home page directly.
- **[Preview the online menu](https://jalalbagheri95.github.io/hayat-gallery-cafe/#/menu)** — open the menu directly.

No account, PHP runtime or database is required. The demo uses the same frontend as the application with an in-memory API simulator. Admin actions are illustrative only: changes are not persisted and disappear when the page is refreshed. Real update installation, rollback, backup downloads and log downloads are disabled. See [DEMO.md](DEMO.md) for details.

## Main features

- Bilingual public website with home, gallery and menu views.
- Independent, mobile-friendly menu with categories and product details, suitable for QR entry.
- Admin dashboard for categories, products, prices, availability and media.
- Visual settings for themes, typography and layout.
- Draft and publish workflow with revision history.
- PHP API with server-side authentication, authorization and CSRF protection.
- Signed software updates, rollback and encrypted full backups.
- Local application and PHP error logs.

## Technology

| Layer | Technology |
|---|---|
| Frontend | React 19, TypeScript, Vite 7 |
| Backend | PHP 8.3+, PDO |
| Database | MariaDB 10.6+ or MySQL 8.0.16+ |
| Routing/API | React hash routes and same-origin `/api/v1` PHP API |
| Deployment | cPanel-compatible hosting; GitHub Actions for releases and demo |

## Requirements

For frontend development:
- Node.js 20.19 or newer
- npm

For a complete local installation:
- PHP 8.3 or newer
- MariaDB 10.6 or newer, or MySQL 8.0.16 or newer
- PHP extensions required by the backend: PDO MySQL, ZipArchive, Fileinfo and Mbstring

## Quick start: frontend only

```bash
npm ci
npm run dev
```

Vite prints the local development URL. The main routes are:

- `/#/home` — public home page
- `/#/gallery` — gallery
- `/#/menu` — online menu
- `/#/admin` — admin dashboard (requires the backend for real data and authentication)

## Run the complete application locally

1. Create a development database and database user.
2. Copy `backend/config/application.example.php` to `backend/config/local.php` and configure the connection.
3. Create the backup machine key, run migrations and create the first administrator:

   ```bash
   php backend/bin/create-backup-key.php
   php backend/bin/migrate.php
   php backend/bin/create-admin.php
   ```

4. Start the PHP API:

   ```bash
   php -S 127.0.0.1:8080 backend/public/api/index.php
   ```

5. In another terminal, configure the local API proxy and start Vite:

   ```bash
   cp .env.example .env.local
   npm run dev
   ```

`API_PROXY_TARGET` is a development-only proxy setting. Database credentials belong only in `backend/config/local.php`; never put them in frontend environment variables or commit them. A fresh installation has no public menu content until an administrator creates and publishes it.

## Demo development

Run the isolated demo locally:

```bash
VITE_DEMO_MODE=true npm run dev
```

Build the demo:

```bash
VITE_DEMO_MODE=true npm run build
```

Every push to `main` triggers [the GitHub Pages workflow](.github/workflows/demo-pages.yml). The normal production build continues to use the PHP API. The demo build does not.

## Releases

Official install and update packages are generated by [the release workflow](.github/workflows/release.yml) when a version tag such as `v1.3.0` is pushed. The tag must point to a commit reachable from `main`.

The workflow runs frontend build, PHP validation, backend tests, disposable MariaDB integration tests, backup/restore tests and signed update/rollback tests before publishing the release assets. Release signing requires the GitHub Actions secret `RELEASE_SIGNING_PRIVATE_KEY`. The private signing key must never be committed or included in a package; the trusted public key is stored at `backend/config/release-public.pem`.

See [GitHub Releases](https://github.com/jalalbagheri95/hayat-gallery-cafe/releases) for install and update packages.

## Validation

```bash
npm run build
npm run test:backend
```

The integration tests require a disposable test database. Never point test commands at a production database. The release workflow provisions its own disposable MariaDB service for integration testing.

## Project documentation

- [Changelog](CHANGELOG.md) — release history and notable changes.
- [Demo guide](DEMO.md) — demo architecture, limitations and deployment.
- [Persian README](README.fa.md) — راهنمای فارسی پروژه.
- [Beta installation and test guide](BETA-INSTALL-AND-TEST.fa.md) — راهنمای نصب و پذیرش نسخه آزمایشی.
- [Contributing](CONTRIBUTING.md) — contribution and development rules.

## License

The project source code is licensed under the **GNU Affero General Public License v3.0 only (AGPL-3.0-only)**. See the [`LICENSE`](LICENSE) file for the complete license text.

AGPL-3.0 allows commercial use, modification and redistribution, subject to its conditions. In particular, if you modify the program and let users interact with that modified version over a network, you must offer those users the Corresponding Source of the version they are using under the license terms.

Third-party components and assets may be distributed under their own licenses. For example, the font licenses are included in [`public/fonts/licenses/`](public/fonts/licenses/); those notices remain applicable and are not replaced by this project's license.
