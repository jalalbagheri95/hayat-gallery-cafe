# Baseline Inventory و وضعیت شروع مهاجرت

> Sprint: 0 — تثبیت وضعیت موجود
> تاریخ بررسی: 2026-12-28
> وضعیت: تکمیل‌شده؛ مبنای مقایسه برای Sprintهای بعدی

## ۱. هدف و دامنه

این سند وضعیت قابل مشاهده برنامه پیش از شروع پیاده‌سازی Backend مستقل را ثبت می‌کند. هدف، جلوگیری از حذف ناخواسته قابلیت‌های فعلی، مشخص‌کردن وابستگی‌هایی است که باید جایگزین شوند و تعریف آزمون‌های رگرسیون برای حفظ ظاهر و رفتار برنامه.

طبق تأیید مالک پروژه، هیچ نسخه Live از این برنامه روی سرور نصب نشده است. بنابراین در این مهاجرت، انتقال دیتابیس یا سازگاری با داده‌های Production در دامنه نیست. ساختار MariaDB از صفر ایجاد می‌شود. با این حال، مدل فعلی و فایل Schema مرجع رفتار و نام فیلدها هستند و باید در طراحی جدید پوشش داده شوند.

## ۲. وضعیت Repository و ابزارها

| مورد | وضعیت مشاهده‌شده |
|---|---|
| Branch | `main` |
| نسخه برنامه در `package.json` | `1.2.3` |
| Frontend | React 19 + TypeScript 5.9 + Vite 7 |
| Package manager | npm؛ `package-lock.json` در مخزن |
| Supabase client | `@supabase/supabase-js` 2.x |
| UI icons | `lucide-react` |
| QR | `qrcode.react` |
| PHP CLI محلی | 8.5.14 |
| PHP extensions مشاهده‌شده | PDO، pdo_mysql، fileinfo، mbstring، openssl، zip |
| MariaDB CLI | موجود |
| اتصال MariaDB محلی | اتصال root از Socket در زمان بررسی برقرار نشد |
| مرورگر تست محلی | Chromium و Firefox موجود |
| Playwright/Puppeteer | نصب نیست |

نسخه PHP محلی 8.5.14 است و برای هدف PHP 8.3+ مناسب است؛ اما این موضوع سازگاری روی هاست را ثابت نمی‌کند. نسخه و Extensionهای هاست باید هنگام نصب با Installer بررسی شوند.

## ۳. ساختار فعلی پروژه

```text
hayat-gallery-cafe/
├── src/
│   ├── App.tsx       # صفحات، state، منطق Admin و اتصال Supabase
│   ├── data.ts       # داده‌های پیش‌فرض و Demo/localStorage
│   ├── types.ts      # مدل‌های Category/Product/Settings/Snapshot/Revision
│   ├── styles.css    # طراحی و Responsive UI
│   └── main.tsx
├── public/brand/     # تصاویر و دارایی‌های ثابت برند
├── design-preview/   # پیش‌نمایش‌های HTML مستقل؛ مستقل از React باقی بمانند
├── supabase/
│   └── schema.sql    # Schema، RLS، RPC و Storage policies فعلی
├── .github/workflows/
├── package.json
└── docs/
```

در وضعیت فعلی، منطق API در `src/App.tsx` متمرکز است. جداسازی API client و ماژول‌های UI در Sprint 6 و Backend مستقل در Sprintهای 1 تا 5 انجام می‌شود.

## ۴. موجودی قابلیت‌های فعلی

### ۴.۱ سایت عمومی

- صفحه خانه با Hero تصویری/ویدیویی و CTAهای منو.
- بخش داستان/تجربه و گالری تصاویر.
- بخش معرفی منو در صفحه خانه.
- صفحه منوی مستقل با دسته‌بندی‌ها و فهرست محصولات.
- Grid/List/Hybrid layout و تنظیمات تعداد ستون‌ها.
- محصولات ویژه، وضعیت موجودی و نمایش قیمت.
- نمایش دوزبانه فارسی/انگلیسی.
- تم روشن/تیره و امکان کنترل نمایش تغییر تم.
- QR Code برای مسیر `/#/menu`.
- مسیرهای Hash: `/#/home`, `/#/menu`, `/#/admin`, `/#/preview`.
- طراحی Responsive برای دسکتاپ، تبلت و موبایل.

### ۴.۲ پنل مدیریت

- ورود مدیر در حالت Supabase.
- فهرست، ایجاد، ویرایش و حذف Category.
- فهرست، ایجاد، ویرایش و حذف Product.
- قیمت پایه و Variantهای محصول.
- وضعیت فعال/غیرفعال، موجودی و Featured.
- مرتب‌سازی Category و Product.
- تغییر گروهی قیمت با درصد.
- تنظیمات نام کافه، شعار، آدرس و ارز.
- تنظیم زبان پیش‌فرض و نمایش قیمت.
- مدیریت لوگو، Hero، گالری، ویدیوی Hero و فونت.
- تنظیمات Design شامل رنگ، فونت، Typography، Layout و Home sections.
- Preview پیش‌نویس قبل از انتشار.
- Publish و ساخت Revision.
- Restore یک Revision به Draft؛ انتشار جداگانه برای عمومی شدن.
- Import/Export فایل JSON منو.

### ۴.۳ قابلیت‌هایی که نباید با Backup کامل اشتباه شوند

قابلیت فعلی Import/Export در پنل، JSON مربوط به تنظیمات، Category و Product را جابه‌جا می‌کند. این قابلیت شامل فایل‌های باینری رسانه، کد برنامه، Schema دیتابیس، تنظیمات سرور و همه داده‌های سیستمی نیست؛ بنابراین جایگزین Full Backup/Restore جدید نخواهد بود.

## ۵. مدل داده فعلی

### Category

- `id`, `name_fa`, `name_en`, `image_url`, `sort_order`, `is_active`, `created_at`.

### Product

- `id`, `category_id`, `name_fa`, `name_en`, `description_fa`, `description_en`.
- `price`, `image_url`, `variants`.
- `is_available`, `is_active`, `is_featured`, `sort_order`, `created_at`.

### MenuSettings

- نام و شعار فارسی/انگلیسی، آدرس فارسی/انگلیسی.
- `logo_url`, `hero_image_url`, `hero_video_url`, دو URL گالری.
- `currency`, `default_language`, `show_prices`.
- `design` شامل رنگ‌ها، فونت‌ها، Typography، Layout و Homepage settings.

### MenuSnapshot و Revision

- Snapshot شامل `settings`, `categories`, `products`, `published_at` است.
- Revision شامل شناسه، شماره نسخه، خلاصه، زمان انتشار، مدیر منتشرکننده و Snapshot است.

مرجع دقیق TypeScript: `src/types.ts` و `src/data.ts`. طراحی MariaDB باید این فیلدها را حفظ کند یا برای هر حذف/تغییر، دلیل و اثر UI را مستند کند.

## ۶. وابستگی‌های فعلی Supabase

| قابلیت | محل استفاده فعلی | جایگزین در معماری هدف |
|---|---|---|
| Supabase Client | `src/App.tsx` | API client داخلی در React |
| Auth Session | `supabase.auth.getSession`, `onAuthStateChange` | PHP Session |
| Login/Logout | `signInWithPassword`, `signOut` | `/auth/login`, `/auth/logout` |
| Admin allowlist | جدول `admin_users` و `user_id` | `admin_users` مستقل در MariaDB |
| Draft Categories | `menu_categories` | PHP Admin API + MariaDB |
| Draft Products | `menu_products` | PHP Admin API + MariaDB |
| Draft Settings | `menu_settings` | PHP Admin API + MariaDB |
| Published Snapshot | `public_menu` | Public Menu API |
| Publish | RPC `publish_menu()` | Publishing Service + DB transaction |
| Restore/Import Draft | RPC `replace_menu_draft()` | Revisions/Import Service |
| Revision history | `menu_revisions` | جدول Append-only در MariaDB |
| Media upload | Supabase Storage bucket `menu-images` | `public_html/uploads/` + `media_files` |
| Access control | RLS policies و grants | PHP middleware + authorization در هر Use Case |

فایل `supabase/schema.sql` علاوه بر جداول، توابع `is_menu_admin`, `set_updated_at`, `publish_menu`, `replace_menu_draft`، سیاست‌های RLS و Storage policies دارد. این SQL مبتنی بر PostgreSQL است و مستقیماً روی MariaDB اجراشدنی نیست.

## ۷. Demo Mode فعلی و محدودیت‌هایش

- فعال‌شدن Demo Mode به نبود متغیرهای `VITE_SUPABASE_URL` و `VITE_SUPABASE_PUBLISHABLE_KEY` وابسته است.
- داده‌های Draft، Publication و Revision در `localStorage` ذخیره می‌شوند.
- ورود مدیر در Demo Mode عملاً غیرفعال است و مسیر Admin بدون Auth باز می‌شود.
- فایل‌های Media در Demo Mode به Data URL تبدیل می‌شوند و محدودیت حجم کوچک‌تری دارند.
- داده‌ها بین مرورگرها یا دستگاه‌ها همگام نمی‌شوند.

Demo Mode فعلی فقط برای بررسی UI است و نباید به‌عنوان پنل مدیریتی Production باقی بماند. پس از اتصال React به PHP API، داده‌های اصلی از Backend خوانده می‌شوند. ذخیره محلی صرفاً برای ترجیحات UI غیرحساس مجاز خواهد بود.

## ۸. وضعیت آزمون Baseline

| آزمون | نتیجه | توضیح |
|---|---|---|
| `npm run build` | PASS | TypeScript و Vite build موفق شدند |
| Chunk size | Warning | فایل JS اصلی حدود 621 kB و بالاتر از آستانه هشدار 500 kB است؛ فعلاً مانع Build نیست |
| Vite HTTP response | PASS | پاسخ `200 OK` روی localhost |
| Chromium route smoke test | PASS | مسیرهای home/menu/admin/preview رندر شدند |
| Home content smoke test | PASS | Hero و بخش‌های خانه در DOM مشاهده شدند |
| Menu content smoke test | PASS | هدر منو، دسته‌بندی و فهرست محصولات مشاهده شدند |
| Admin content smoke test | PASS | داشبورد و کنترل‌های مدیریت در Demo Mode مشاهده شدند |
| Preview content smoke test | PASS | نشانگر Preview تغییرات منتشرنشده مشاهده شد |
| PHP CLI | PASS | PHP 8.5.14 و Extensionهای ضروری موجودند |
| MariaDB connection | NOT AVAILABLE | اتصال محلی root از Socket برقرار نشد؛ تست Migration در Sprint 1 به محیط DB تست نیاز دارد |
| Automated browser framework | NOT INSTALLED | Playwright/Puppeteer نصب نیست؛ در Sprint 7 تصمیم‌گیری می‌شود |

هشدار Chunk در Baseline ثبت شد. تغییر code-splitting در Sprint 7 و فقط در صورت اثبات عدم رگرسیون UI بررسی می‌شود.

## ۹. تغییرات خارج از محدوده Sprint 0

در شروع Sprint 0 این فایل‌ها از قبل تغییر داده شده یا Untracked بودند:

- `README.fa.md`
- `README.md`
- `.github/`

این تغییرات به Sprint 0 تعلق ندارند و در Commit این Sprint وارد نمی‌شوند. هیچ‌یک از آن‌ها بازنویسی یا پاک‌سازی نشده‌اند.

## ۱۰. معیار خروج از Sprint 0

- موجودی قابلیت‌های عمومی و مدیریتی ثبت شده باشد.
- مدل داده و وابستگی‌های Supabase مشخص شده باشند.
- رفتار Draft/Published/Revision و Import/Export مستند شده باشد.
- Build پایه موفق باشد.
- مسیرهای اصلی با مرورگر محلی Smoke Test شده باشند.
- محدودیت‌های محیط تست و موارد نیازمند پیگیری ثبت شده باشند.
- هیچ داده Live یا Production تغییر نکرده باشد.

تمام معیارهای Sprint 0 در محیط فعلی برآورده شده‌اند. اتصال MariaDB و تست Migration مربوط به Sprint 1 است و مانع خروج Sprint 0 نیست.
