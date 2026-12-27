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

### Demo and cloud modes
- Without Supabase environment variables, the app automatically runs in Demo mode. The admin route is available without login and data is stored in this browser's `localStorage` only.
- Demo mode is suitable for UI and workflow evaluation; it does not synchronize data between browsers or devices.
- For cloud mode, copy `.env.example` to `.env.local` and set `VITE_SUPABASE_URL` and `VITE_SUPABASE_PUBLISHABLE_KEY`.
- Run `supabase/schema.sql` in the Supabase SQL Editor and add the administrator's user ID to `admin_users`.
- Restart the Vite dev server after changing environment variables.

Build and preview:

```bash
npm run build
npm run preview
```

Routes:
- `/#/home`
- `/#/menu`
- `/#/admin`

## Admin dashboard
Includes product/category management, prices and availability, media, visual design settings, light/dark palettes, typography, layout, drafts, publishing, revision history and backups.

## Supabase
Copy `.env.example` to `.env.local`, add the Supabase project URL and publishable key, then run `supabase/schema.sql` in the SQL editor. Never expose the `service_role` key in browser code or client environment variables.

## Version 1.2.0
- Removed the duplicate “A closer look” and “Visit” sections and their navigation links.
- Fixed configurable title line breaks. Newlines and textual `<br>` tags are rendered as actual line breaks without injecting HTML.
- Improved text contrast in light and dark themes.
- Added a restrained clay accent for typographic highlights while retaining the brand’s green palette.
- Migrates only untouched legacy defaults and preserves user-customized design values.

## Validation note
The ZIP, local asset paths, and TypeScript/TSX, CSS and HTML syntax were checked. npm dependency installation timed out in the packaging environment, so a full Vite production build could not be verified here; run it locally after `npm install`.


## Version 1.2.3 changes
- The “Explore Hayat” hero control is a functional glass button that scrolls to the combined story/gallery section.
- The Persian “View menu” CTA arrow points left.
- Story and experience are combined; the gallery is a compact three-image composition.
- The home menu feature uses shorter copy and a full-section, softly animated grid.
- The static home preview has been updated to match the app.


Version 1.2.3 fixes the hero controls and their click targets, makes the language switch fit the home header, adds an arrow/keyboard/swipe-enabled multi-image gallery lightbox, and replaces the oversized side-only menu intro tile with a compact full-width animated grid.
