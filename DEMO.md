# Interactive GitHub Pages demo

The demo is a separate Vite build of the React application. It uses the same UI as the production application but replaces the API transport with an in-memory fixture adapter.

## Local development

```bash
VITE_DEMO_MODE=true npm run dev
```

Open `http://localhost:5173/hayat-gallery-cafe/#/admin` to enter the admin interface directly. No credentials are required.

## Production build

```bash
VITE_DEMO_MODE=true npm run build
```

The demo build uses `/hayat-gallery-cafe/` as its Vite base path. The normal production build remains unchanged and continues to use the PHP API.

## Behavior and safety boundary

- Demo API calls are intercepted in the frontend. The demo build does not send requests to `/api/v1` or require PHP, a database, a session, or CSRF.
- Sample content and simulated admin changes exist only in JavaScript memory. Refreshing the page resets the demo to its original fixtures.
- Product, category, settings, publishing, revision, backup, log and update-check screens use simulated responses.
- Real update installation and rollback are blocked. Backup downloads and real log downloads are not available.
- Uploaded demo media is represented by a sample media record; no file is uploaded or retained.
- Do not put credentials, customer data, private media, API keys or production exports in demo fixtures.

## Automatic deployment

`.github/workflows/demo-pages.yml` builds the demo on every push to `main` and deploys the `dist` artifact to GitHub Pages. The release workflow remains tag-triggered and independent.

The repository's GitHub Pages setting must use **GitHub Actions** as its build and deployment source. The expected URL for this repository is:

`https://jalalbagheri95.github.io/hayat-gallery-cafe/`

