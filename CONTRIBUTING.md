# Contributing

Thank you for your interest in improving Hayat Gallery Café. This document describes the expected workflow for bug reports, feature proposals and code contributions.

## Before you start

- Check the [README](README.md), [Persian README](README.fa.md), [demo guide](DEMO.md) and [changelog](CHANGELOG.md) for existing behavior and project context.
- Search existing issues before opening a new one.
- For substantial changes, open an issue or discussion first so the proposed behavior and scope can be agreed on.
- Do not submit credentials, customer information, production database exports, private media, signing keys or other secrets.

## Development environment

The frontend requires Node.js 20.19+ and npm. A complete local application also requires PHP 8.3+, MariaDB 10.6+ or MySQL 8.0.16+, and the PHP extensions documented in the README.

```bash
npm ci
npm run dev
```

For the complete PHP/API setup, follow the [README instructions](README.md#run-the-complete-application-locally).

To work on the GitHub Pages demo:

```bash
VITE_DEMO_MODE=true npm run dev
```

Demo data is held in memory and resets on refresh. Do not mistake a successful demo interaction for a successful backend integration test.

## Project boundaries

- Keep the React frontend and PHP backend responsibilities separate.
- Public menu views must use published data from the API; draft data is administrator-only.
- Admin mutations require server-side authorization and CSRF protection.
- Do not store credentials, session data or menu content in browser storage.
- Keep database credentials in `backend/config/local.php`; never commit this file.
- Use MariaDB migrations in `backend/database/migrations/` for schema changes. `supabase/schema.sql` is historical reference material, not an active migration path.
- Preserve the signed online-update verification and backup/rollback safeguards.
- Keep demo API simulation isolated from the production API transport.

## Code changes

1. Make focused changes with a clear purpose.
2. Follow the existing TypeScript, React, PHP and CSS conventions in nearby files.
3. Add or update tests when behavior changes, especially for authorization, API validation, migrations, backup/restore and update installation.
4. Update `CHANGELOG.md` for user-visible changes intended for a release. Add the release heading and date at the top.
5. Update README or other documentation when setup, behavior, configuration or deployment changes.
6. Do not include generated output such as `dist/`, `node_modules/`, local environment files or runtime data unless a task explicitly requires it.

## Validation

Run the relevant checks before submitting a pull request:

```bash
npm run build
npm run test:backend
```

For backend integration changes, also run the relevant integration tests using a disposable test database:

```bash
php backend/tests/run-api-integration.php
php backend/tests/run-backup-integration.php
php backend/tests/run-update-installation-integration.php
```

Never run integration tests against production data. Report any checks that could not be run and include their environmental blockers.

## Pull requests

- Use a descriptive title and explain the problem, solution and user-visible impact.
- Keep each pull request focused; unrelated refactors should be submitted separately.
- Include screenshots or a short recording for visual changes, including responsive layouts where relevant.
- List the commands/tests run and their actual results.
- Call out database migrations, compatibility changes, security implications and release-note updates.
- Do not merge or deploy without maintainer approval.

## Commit messages

Use short Conventional Commit-style messages, for example:

- `feat: add menu item scheduling`
- `fix: prevent footer overlap on mobile`
- `docs: clarify local installation`
- `test: cover update rollback failure`

## Security issues

Do not report exploitable vulnerabilities in public issues or pull requests. Contact the project maintainer privately and include a concise description, affected versions and safe reproduction details. Do not include real customer data or production secrets.

## License and contributions

The project is licensed under [GNU AGPL v3.0 only](LICENSE) (`AGPL-3.0-only`). Contributions intended for inclusion in the project must be compatible with this license, and contributors must have the right to submit the code under these terms. By submitting a contribution, you agree that it may be distributed as part of the project under AGPL-3.0-only. This does not transfer ownership of your copyright.

Third-party dependencies, fonts, images and other assets may have separate licenses. Preserve their notices and comply with their individual terms.

