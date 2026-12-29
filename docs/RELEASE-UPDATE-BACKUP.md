# سیستم Release، Update، Rollback و Backup

> وضعیت: پیش‌نویس طراحی برای تأیید پیش از شروع Sprintها
> مبنای طراحی: الگوی عملیاتی استفاده‌شده در j-block.ir، تطبیق‌یافته با PHP و MariaDB/MySQL و استقرار در `public_html`

## ۱. اهداف و مرزبندی

این سند سه قابلیت مستقل را تعریف می‌کند:

1. **Release:** ساخت و انتشار بسته قابل نصب از مخزن.
2. **Update/Rollback:** نصب نسخه جدید برنامه از پنل مدیر و بازگشت به نسخه قبل در صورت شکست.
3. **Full Backup/Restore:** تهیه و دریافت بک‌آپ کامل فایل‌های برنامه، Media و دیتابیس و بازگردانی آن.

این گردش‌ها با انتشار محتوای کافه (Draft → Published) یکی نیستند. انتشار منو نباید Release نصب کند و Update برنامه نباید Draft، تنظیمات، Revisionها یا Media را پاک یا جایگزین کند.

## ۲. الگوی Release

### ۲.۱ انواع بسته

دو Artifact از یک Tag ساخته می‌شود:

- **Install Package:** بسته نصب اولیه شامل همه فایل‌های قابل استقرار در ریشه `public_html`، Installer و Migrationها؛ بدون فایل‌های توسعه و Secret.
- **Update Package:** بسته محدود به فایل‌های مجاز برنامه و Migrationهای جدید؛ هرگز داده‌های سایت، تنظیمات محلی یا Media را جایگزین نمی‌کند.

هر دو بسته فقط شامل فایل‌هایی هستند که باید در `public_html` قرار گیرند. سورس توسعه، `node_modules`, تست‌ها، مستندات، `.git`, `.env`, فایل‌های محلی، کلید خصوصی، لاگ، Backup و Cache در بسته نیستند.

### ۲.۲ نام‌گذاری پیشنهادی

```text
hayat-gallery-cafe-install-v1.0.0.zip
hayat-gallery-cafe-update-v1.0.0.zip
hayat-gallery-cafe.manifest.json
hayat-gallery-cafe.manifest.json.sig
```

نسخه Release از Tag معنایی `vMAJOR.MINOR.PATCH` گرفته می‌شود. Tag باید به Commit قابل دسترس از `main` اشاره کند.

### ۲.۳ Manifest و امضای دیجیتال

Manifest حداقل شامل موارد زیر است:

```json
{
  "manifest_version": 1,
  "product": "hayat-gallery-cafe",
  "version": "1.2.4",
  "commit": "<git-commit-sha>",
  "built_at": "<UTC ISO-8601>",
  "min_php": "8.3.0",
  "min_mariadb": "10.6.0",
  "schema_min": 7,
  "schema_max": 8,
  "schema_target": 8,
  "release_notes_url": "https://github.com/<owner>/<repo>/releases/tag/v1.2.4",
  "update_archive": {
    "file": "hayat-gallery-cafe-update-v1.2.4.zip",
    "url": "https://github.com/<owner>/<repo>/releases/download/v1.2.4/hayat-gallery-cafe-update-v1.2.4.zip",
    "sha256": "<sha256>",
    "size": 123456
  },
  "install_archive": {
    "file": "hayat-gallery-cafe-install-v1.2.4.zip",
    "url": "https://github.com/<owner>/<repo>/releases/download/v1.2.4/hayat-gallery-cafe-install-v1.2.4.zip",
    "sha256": "<sha256>",
    "size": 234567
  }
}
```

Manifest شامل نام فایل، URL، اندازه بایت و SHA-256 هر دو بسته Install و Update است. SHA-256 کل آرشیو تمام فایل‌ها و Migrationهای داخل آن را پوشش می‌دهد؛ MigrationRunner نیز checksum مستقل هر فایل Migration را هنگام اجرا در `schema_migrations` ثبت و در اجرای بعدی تطبیق می‌دهد.

- امضای Manifest با **RSA-SHA256** و کلید خصوصی مورد اعتماد ساخته می‌شود.
- فایل Signature جدا از Manifest و با نام `hayat-gallery-cafe.manifest.json.sig` منتشر می‌شود.
- کلید عمومی متناظر داخل برنامه نصب‌شده قرار می‌گیرد.
- کلید خصوصی فقط در محیط امن Release/Secret Store نگهداری می‌شود و هرگز وارد Repository، هاست یا ZIP نمی‌شود.
- در GitHub Actions کلید خصوصی با نام Secret برابر `RELEASE_SIGNING_PRIVATE_KEY` تعریف می‌شود؛ Workflow فقط در مرحله امضای Manifest به آن دسترسی دارد.
- Updater ابتدا امضای Manifest و سپس SHA-256 و اندازه ZIP را بررسی می‌کند.
- نبود Signature، امضای نامعتبر، محصول/نسخه ناسازگار یا Hash اشتباه باعث رد کامل بسته می‌شود.

کلید عمومی و سیاست چرخش کلید باید نسخه‌بندی شوند تا تعویض کلید بدون شکستن نصب‌های قبلی ممکن باشد.

برای دریافت Release، PHP باید cURL یا `allow_url_fopen=On` داشته باشد. تمام درخواست‌ها HTTPS هستند، اعتبارسنجی TLS فعال است و Host مقصد و هر Redirect با Allowlist کنترل می‌شود.

## ۳. ساخت بسته در CI

Workflow فعلی `.github/workflows/release.yml` این مراحل را اجرا می‌کند:

1. Checkout کامل Repository و تأیید Tag روی `main`.
2. نصب وابستگی‌های Node با `npm ci` و Build فرانت‌اند.
3. اجرای PHP lint روی تمام فایل‌های PHP.
4. اجرای تست‌های Unit/Integration و تست قرارداد API در محیط CI.
5. اجرای بررسی Migrationها و Release Manifest.
6. کپی فایل‌ها به Staging با Allowlist صریح؛ نه Zip کردن کل Repository.
7. ساخت Install Package و Update Package.
8. محاسبه SHA-256، ساخت Manifest و امضای دیجیتال آن.
9. اعتبارسنجی امضا با کلید عمومی و انتشار دارایی‌ها در GitHub Release.

کلید خصوصی در GitHub Actions Secret با نام `RELEASE_SIGNING_PRIVATE_KEY` نگهداری می‌شود. کلید توسعه محلی در `.local-secrets/release-private.pem` قرار دارد و توسط `.gitignore` حذف شده است؛ کلید عمومی `backend/config/release-public.pem` در بسته نصب و Update قرار می‌گیرد.

Fingerprint کلید عمومی (SHA-256 روی DER): `af80814af18848f46f6d0529c1642b34589246bf02fa5c32d88b4e109ffc56ff`. پیش از تنظیم Secret یا چرخش کلید، Fingerprint باید با کلید عمومی Commit‌شده تطبیق داده شود.

فایل‌های `docs/` با `export-ignore` از Git Archive حذف می‌شوند؛ با این حال بسته‌ساز باید Allowlist مستقل داشته باشد تا امنیت بسته فقط به `.gitattributes` وابسته نباشد.

## ۴. Allowlist و حفاظت از داده‌های هاست

فهرست مسیرهای مجاز در `UpdateArchiveValidator` کنترل می‌شود. Allowlist بسته Update فعلی:

- `index.html` و `assets/` خروجی React.
- `api/` و `app/` کد PHP.
- فایل‌های ثابت برنامه مانند `brand/` فقط در صورت تعلق به Release.
- `config/application.example.php` و `config/release-public.pem`؛ فایل محلی `config/local.php` هرگز جایگزین نمی‌شود.
- `database/migrations/` فایل‌های Migration نسخه‌بندی‌شده.

فایل `.htaccess` ریشه، قواعد `uploads/` و `storage/` فقط در Install Package قرار می‌گیرند و Update Package آن‌ها را جایگزین نمی‌کند.

موارد محافظت‌شده و خارج از Update:

- `config/local.php` و هر فایل حاوی تنظیمات اتصال دیتابیس یا Secret.
- تمام `uploads/` و فایل‌های Media مدیر.
- `storage/backups/`, `storage/update-backups/`, `storage/logs/` و فایل‌های داده‌ای Storage.
- Draft، Published، Revision و سایر داده‌های MariaDB.
- کلید خصوصی امضا و هر کلید/رمز محیطی.

Updater باید ZIP را بدون استخراج مستقیم روی مقصد بررسی کند و موارد زیر را رد کند:

- Path Traversal مانند `../` یا مسیر Absolute.
- Symlink، Hardlink و فایل‌های ویژه.
- مسیر تکراری، نام مبهم یا اختلاف حروف/مسیر که باعث overwrite ناخواسته شود.
- فایل ناشناخته یا خارج از Allowlist.
- پسوند/محتوای اجرایی غیرمجاز در مسیر Media.
- بسته‌ای که Manifest آن با محتوای واقعی ZIP تطبیق ندارد.

فایل ناشناخته روی هاست حذف نمی‌شود. Update نباید برای پاک‌سازی فایل‌ها کل پوشه مقصد را Mirror یا Replace کند.

## ۵. چرخه Update از پنل

مسیر UI پیشنهادی: بخش **سیستم → به‌روزرسانی** در پنل مدیریت.

```text
Check Release
   │
   ▼
Verify Manifest Signature + ZIP SHA-256
   │
   ▼
Check PHP / Database Engine + Version / Schema Compatibility
   │
   ▼
Acquire Update Lock + Maintenance Mode
   │
   ▼
Create Full Pre-update Backup (files + DB)
   │
   ▼
Extract to protected temporary directory
   │
   ▼
Validate paths and files against Allowlist
   │
   ▼
Replace application files + run versioned migrations
   │
   ▼
Health checks and smoke tests
   │
   ├── Success: record version, release lock, disable maintenance
   │
   └── Failure: restore files + database, record failure, release lock
```

جزئیات:

1. Check فقط اطلاعات Release را می‌خواند و هیچ تغییری روی هاست ایجاد نمی‌کند.
2. مدیر نسخه، Change Log و پیش‌نیازها را می‌بیند و نصب را صریحاً آغاز می‌کند.
3. امضا، Hash، نسخه PHP، نوع و نسخه دیتابیس و بازه سازگاری Schema در سرور بررسی می‌شوند؛ بررسی مرورگر کافی نیست.
4. یک Lock اتمیک در فایل محافظت‌شده و/یا `system_state` ایجاد می‌شود. اجرای هم‌زمان Update یا Restore رد می‌شود.
5. Maintenance Mode فعال می‌شود و درخواست‌های تغییردهنده متوقف می‌شوند.
6. Backup کامل پیش از Update گرفته و سلامت آن بررسی می‌شود.
7. ZIP در `storage/temporary/` استخراج و کامل اعتبارسنجی می‌شود.
8. فقط فایل‌های Allowlist شده جایگزین می‌شوند. فایل‌های موجود خارج از بسته دست‌نخورده می‌مانند.
9. Migrationهای اجرا‌نشده با ترتیب و ثبت checksum اجرا می‌شوند.
10. Health Check شامل Bootstrap، اتصال DB، Schema version، API عمومی و فایل‌های کلیدی اجرا می‌شود.
11. در موفقیت، نسخه نصب‌شده ثبت و Maintenance/Lock برداشته می‌شود.
12. در شکست، فایل‌های برنامه و دیتابیس از Backup پیش از Update بازگردانده می‌شوند. گزارش شکست ثبت می‌شود.

عملیات طولانی باید وضعیت مرحله‌ای داشته باشد و با درخواست‌های کوتاه Poll شود؛ اتصال مرورگر نباید تنها عامل زنده ماندن فرآیند باشد. در هاست اشتراکی، زمان اجرای PHP و محدودیت‌های cPanel در طراحی Worker لحاظ می‌شود.

در Sprint 8، پنل بررسی امضای Manifest، سازگاری نسخه و دریافت/اعتبارسنجی بسته را اضافه کرد. در Sprint 9 نصب و Rollback نیز به پنل متصل شده‌اند؛ هر دو عملیات پیش از تغییر، Snapshot کامل و قابل بازیابی می‌سازند.

## ۶. Migration و Rollback نرم‌افزار

Migrationها نسخه‌بندی‌شده و دارای checksum هستند. هر Release نسخه Schema موردنیاز و نسخه هدف را اعلام می‌کند.

- Migration فقط از مسیر Updater/Installer اجرا می‌شود، نه در هر درخواست سایت.
- Migration موفق در `schema_migrations` ثبت می‌شود.
- اجرای دوباره Migration ثبت‌شده ممنوع یا بدون اثر است.
- DDL در MariaDB ممکن است Implicit Commit داشته باشد؛ نباید فرض شود Transaction معمولی تمام DDL را Rollback می‌کند.
- قبل از اجرای Migration، Dump دیتابیس گرفته می‌شود.
- در شکست Update، Restore کامل دیتابیس از همان Dump پیش از Update اجرا می‌شود.
- در حین Update، Maintenance Mode باید نوشتن کاربران را متوقف کند تا Restore دیتابیس داده جدیدی را حذف نکند.
- اگر Restore دیتابیس یا فایل‌ها شکست خورد، سیستم باید Lock را حفظ کند، سایت را در حالت Maintenance امن نگه دارد و خطای بحرانی قابل مشاهده برای مدیر ثبت کند؛ اعلام موفقیت ممنوع است.

Rollback دستی به نسخه قدیمی نیز از طریق پنل فقط وقتی مجاز است که Backup سازگار موجود باشد. اگر Schema فعلی از نسخه قدیمی‌تر جدیدتر است، بازگردانی فقط با بازیابی مجموعه کامل فایل+DB انجام می‌شود؛ جایگزینی فایل‌های قدیمی روی دیتابیس جدید مجاز نیست.

در Rollback، پس از بازیابی Snapshot هدف، تاریخچه جاری `system_releases`، `system_updates` و `backup_records` با حفظ شناسه‌ها و روابط خارجی دوباره ادغام می‌شود و یک Release از نوع `rollback` به تاریخچه افزوده می‌شود. بنابراین Rollback نسخه‌های جدیدتر را از تاریخچه حذف نمی‌کند و Snapshotهای لازم برای بازگشت دوباره به نسخه‌های قبلی در دسترس می‌مانند.

## ۷. نگهداری نسخه‌ها و تاریخچه

```text
storage/
├── releases/
│   ├── v1.0.0.zip
│   ├── v1.0.1.zip
│   └── v1.1.0.zip
└── update-backups/
    ├── before-v1.0.1/
    └── before-v1.1.0/
```

- `releases/` بسته‌های دانلودشده/نصب‌شده را نگه می‌دارد.
- `update-backups/` وضعیت واقعی هاست و دیتابیس پیش از هر Update را نگه می‌دارد.
- Release Archive جایگزین Backup نیست.
- تاریخچه نسخه، Commit، زمان، مدیر آغازکننده، نتیجه و Backup مربوطه در دیتابیس ثبت می‌شود.
- سیاست حذف نسخه‌های قدیمی در تنظیمات System تعریف می‌شود؛ نسخه‌ای که آخرین نقطه بازیابی است نباید حذف شود.
- Backupهای موردنیاز Rollback تا زمان انقضا/حذف کنترل‌شده حفظ می‌شوند.
- پس از Rollback، فایل‌های Release و Backupهای موجود در Storage دست‌نخورده می‌مانند و Metadata آن‌ها در دیتابیس بازیابی‌شده حفظ می‌شود.

## ۸. Full Backup

### ۸.۱ محدوده بک‌آپ

یک بک‌آپ کامل پروژه شامل:

- تمام فایل‌های متعلق به برنامه در `public_html` که برای نصب/اجرای همین برنامه لازم‌اند.
- تمام فایل‌های `uploads/` شامل تصاویر، ویدیوها، فونت‌ها و اسناد.
- خروجی کامل MariaDB شامل جداول، داده‌ها، Indexها، Constraintها و وضعیت Migration.
- Manifest شامل نسخه برنامه، Schema version، تاریخ UTC، فهرست فایل‌ها، اندازه و SHA-256.

فایل‌های موقت، Cache قابل تولید، لاگ‌های چرخشی و خود آرشیوهای Backup از Backup جدید کنار گذاشته می‌شوند تا حجم و بازگشت تکراری ایجاد نشود. فایل‌های نامرتبطی که خارج از محدوده مالکیت این برنامه در `public_html` قرار دارند، بدون پیکربندی صریح وارد بسته نمی‌شوند.

فایل `config/local.php` که شامل اطلاعات اتصال DB و Secret است، در بسته قابل دانلود ذخیره نمی‌شود؛ هنگام Restore، تنظیمات اتصال فعلی هاست حفظ می‌شوند. کلید خصوصی امضای Release نیز هیچ‌گاه Backup یا Export نمی‌شود. کلید ماشین در `config/backup-key.php` جداگانه نگهداری می‌شود، از Backupهای قابل دانلود حذف می‌شود و باید در فرایند Backup سطح سرور حفظ شود. این کلید با اجرای `php bin/create-backup-key.php` یک‌بار ساخته می‌شود و Permission آن `0600` است.

### ۸.۲ فرمت و رمزنگاری

پسوند بسته اختصاصی: `.hpb`

نام نمونه:

```text
hayat-backup-2026-12-28.hpb
```

الگوی رمزنگاری مطابق الگوی عملیاتی j-block.ir:

- AES-256-CTR برای محرمانگی.
- HMAC-SHA256 برای احراز یکپارچگی و اصالت Ciphertext (Encrypt-then-MAC).
- کلیدهای Encryption و MAC مستقل از KDF مشتق می‌شوند.
- Passphrase با PBKDF2-HMAC-SHA256 و Salt تصادفی مشتق می‌شود؛ تعداد Iteration با Benchmark محیط مقصد تعیین و در Header بسته ذخیره می‌شود.
- Nonce/IV، Salt، پارامترهای KDF، نسخه فرمت و HMAC در Header قرار می‌گیرند.
- HMAC با `hash_equals()` بررسی می‌شود و تا پیش از موفقیت MAC هیچ محتوایی Decrypt/Extract نمی‌شود.
- Passphrase فقط از طریق HTTPS برای همان عملیات به سرور ارسال می‌شود؛ ذخیره یا در Log ثبت نمی‌شود. مدیر هنگام ایجاد و Restore آن را وارد می‌کند.
- Backup دستی با Passphrase مدیر رمزنگاری می‌شود؛ Snapshotهای خودکار پیش از Update/Restore با کلید ماشین محافظت می‌شوند تا در صورت شکست عملیات، بازیابی بدون ذخیره Passphrase ممکن باشد.

در پیاده‌سازی باید Encrypt-then-MAC با جداسازی کلیدها رعایت شود. تغییر الگوریتم یا فرمت نیازمند افزایش نسخه فرمت و تست سازگاری است.

### ۸.۳ ساخت Backup

1. مدیر «ایجاد بک‌آپ کامل» را انتخاب و Passphrase را وارد می‌کند.
2. برنامه Lock عملیات Restore/Update متداخل را می‌گیرد و وضعیت سازگار برای Dump/فایل‌ها ایجاد می‌کند.
3. فایل‌های برنامه و `uploads/` به Staging کپی می‌شوند.
4. MariaDB با PDO و Snapshot سازگار در Transaction خوانده می‌شود؛ تعریف جدول‌ها، داده‌ها، Viewها و Triggerها به‌صورت Stream در فایل‌های موقت نوشته می‌شوند تا به اجرای `mysqldump` روی هاست وابسته نباشد.
5. Manifest و checksumها تولید می‌شوند.
6. بسته رمزنگاری و HMAC می‌شود.
7. فایل موقت پس از بررسی نهایی به `storage/backups/` منتقل می‌شود.
8. مدیر فایل را از Endpoint احراز هویت‌شده دانلود می‌کند.

پاسخ دانلود باید `Content-Disposition: attachment` داشته باشد و مسیر فیزیکی Storage را افشا نکند.

## ۹. Restore کامل

Restore عملیاتی حساس و نیازمند تأیید مجدد مدیر است:

1. فایل `.hpb` دریافت و فقط در مسیر موقت محافظت‌شده ذخیره می‌شود.
2. Header، نسخه فرمت، KDF و HMAC اعتبارسنجی می‌شوند.
3. پس از ورود Passphrase و تأیید MAC، بسته Decrypt می‌شود.
4. Manifest، نسخه برنامه، Schema، checksum تمام فایل‌ها و ساختار Dump بررسی می‌شود.
5. مسیرها در برابر Zip Slip، Absolute Path، Symlink و فایل تکراری بررسی می‌شوند.
6. Backup وضعیت فعلی پیش از Restore گرفته می‌شود.
7. Maintenance Mode و Lock فعال می‌شود.
8. فایل‌ها و دیتابیس Restore می‌شوند؛ `config/local.php` از اطلاعات محیط فعلی حفظ یا دوباره تنظیم می‌شود.
9. Health Check و تطبیق Schema/نسخه اجرا می‌شود.
10. در صورت شکست، وضعیت پیش از Restore بازگردانده می‌شود؛ در غیر این صورت عملیات ثبت و Lock برداشته می‌شود. فایل `.hpb` آپلودشده نیز در Storage خصوصی هاست نگهداری و در تاریخچه Backup ثبت می‌شود.

Restore از بسته ناسازگار یا ناقص نباید شروع شود. اگر بازیابی کامل قابل تضمین نباشد، سیستم باید قبل از تغییر مقصد متوقف شود.

## ۱۰. امنیت مسیرها و فایل‌ها

- `storage/` و زیرپوشه‌های آن از HTTP مسدود هستند.
- `uploads/` فقط فایل عمومی موردنیاز سایت را ارائه می‌کند؛ اجرای اسکریپت و Directory Listing ممنوع است.
- Download Backup فقط با Session معتبر، مجوز Admin و شناسه تصادفی رکورد انجام می‌شود.
- فایل ZIP ورودی از نظر اندازه، تعداد Entry، حجم Uncompressed، نسبت Compression و مسیرها محدود می‌شود.
- ZIP Bomb، Path Traversal، Symlink، Duplicate Entry و مسیرهای خارج از Allowlist رد می‌شوند.
- فایل موقت و ناقص پس از شکست پاک می‌شود؛ فایل Backup معتبر موجود جایگزین نمی‌شود.
- عملیات Backup/Restore/Update در Audit Log ثبت می‌شوند؛ Passphrase، DB password و Token در Log نمی‌آیند.
- فایل‌ها با Permission حداقلی ساخته می‌شوند؛ دسترسی نوشتن به `storage/` و `uploads/` فقط برای PHP user لازم است.

## ۱۱. صفحه مدیریت سیستم

پنل سیستم در نسخه اول باید این بخش‌ها را داشته باشد:

### وضعیت و نسخه

- نسخه فعلی برنامه و Schema.
- نسخه جدید موجود، تاریخ و Change Log.
- سازگاری PHP و MariaDB/MySQL و وضعیت Health Check.

### Update

- بررسی Release.
- نمایش جزئیات و پیش‌نیازها.
- نصب با تأیید صریح.
- نمایش مرحله جاری و نتیجه.
- تاریخچه Releaseها و Rollbackهای در دسترس.

### Backup

- ایجاد Backup کامل.
- دانلود Backup.
- فهرست Backupهای موجود و مشخصات آن‌ها.
- Upload و اعتبارسنجی فایل `.hpb`.
- Restore با Passphrase و تأیید دو مرحله‌ای.

هیچ عملیات مخرب صرفاً با بازدید از صفحه یا GET انجام نمی‌شود.

## ۱۲. تست‌های الزامی

### Release و Update

- Manifest با امضای معتبر پذیرفته و امضای نامعتبر رد شود.
- SHA-256 اشتباه، ZIP ناقص و نسخه ناسازگار رد شوند.
- Tag خارج از `main` Release تولید نکند.
- بسته فاقد فایل توسعه، Secret، `docs/`، `node_modules/` و تست باشد.
- مسیر ناشناخته، Traversal، Symlink، Duplicate Entry و ZIP Bomb رد شوند.
- فایل‌های `uploads/`, `config/local.php` و داده‌های Storage پس از Update بدون تغییر بمانند.
- Migration موفق دقیقاً یک‌بار اجرا و ثبت شود.
- قطع عملیات در هر مرحله باعث Restore فایل و DB شود.
- Update هم‌زمان با Update/Restore دوم ممکن نباشد.
- Health Check موفق نسخه جدید را فعال کند؛ Health Check ناموفق Rollback را اجرا کند.

### Backup و Restore

- Backup کامل شامل فایل‌ها، Media و DB باشد.
- تغییر یک Byte باعث شکست checksum/HMAC شود.
- Passphrase نادرست پیش از Extract رد شود.
- Restore Round-trip روی محیط تست، نسخه، Schema، رکوردها و checksum فایل‌ها را حفظ کند.
- قطع Restore موجب بازیابی وضعیت قبلی شود.
- فایل Backup و تنظیمات حساس از HTTP مستقیم قابل دریافت نباشند.
- دانلود Backup از طریق Session مجاز و بدون Session رد شود.

### استقلال عملیات‌ها

- Publish منو هیچ Release نصب نکند.
- Update نرم‌افزار Draft، Published، Revision، Media و تنظیمات را تغییر ندهد.
- Restore محتوای Revision، Release نرم‌افزار را تغییر ندهد.
- Backup شامل هر دو وضعیت Draft و Published و تاریخچه Revision باشد.

## ۱۳. تصمیم‌های باز برای Sprint 0 و Sprint 1

موارد زیر پیش از پیاده‌سازی باید با محیط واقعی و محدودیت هاست نهایی شوند:

1. آیا cPanel اجازه اجرای `mariadb-dump`/`mysqldump` از PHP یا Cron را می‌دهد؟ اگر نه، راهکار Dump سازگار با محدودیت زمان و حجم چیست؟
2. سقف فضای دیسک، زمان اجرای PHP، حافظه و حجم Upload در هاست چقدر است؟
3. آیا Cron در هاست فعال است و می‌توان عملیات طولانی را به Worker واگذار کرد؟
4. آیا Apache قواعد `.htaccess` را برای تمام مسیرهای لازم اعمال می‌کند؟
5. کلید عمومی Release چگونه در نصب اولیه و چرخش کلیدها مدیریت می‌شود؟
6. سیاست نگهداری تعداد/حجم Releaseها و Backupها چیست؟
7. آیا Restore از Backup روی دامنه/هاست دیگری نیز باید پشتیبانی شود؟

تا روشن شدن این موارد، طراحی باید Fail-safe باشد و قابلیت Update/Restore را موفق فرض نکند.

## ۱۴. معیار پذیرش

- Releaseها امضاشده و قابل اعتبارسنجی باشند.
- Install و Update Package فقط فایل‌های مجاز `public_html` را داشته باشند.
- Update از پنل، قبل از تغییر، Backup کامل ایجاد کند.
- Migrationها نسخه‌بندی، ثبت و قابل بازیابی باشند.
- شکست Update فایل و DB را به وضعیت قبل برگرداند.
- فایل‌های Media، تنظیمات محلی و داده‌های برنامه از Update مصون بمانند.
- Backup کامل رمزنگاری‌شده `.hpb` قابل دانلود باشد.
- Restore پس از اعتبارسنجی و Backup از وضعیت فعلی انجام شود.
- نسخه‌های قدیمی و Backupهای لازم برای Rollback طبق سیاست نگهداری حفظ شوند.
- عملیات محتوا، Update نرم‌افزار و Backup/Restore از یکدیگر مستقل بمانند.

## پیوست سازگاری دیتابیس

- موتورهای پشتیبانی‌شده: MariaDB 10.6+ و MySQL 8.0.16+.
- Backup و Restore فقط روی همان Engine پشتیبانی می‌شود؛ Restore بین MariaDB و MySQL تضمین نشده و رد می‌شود.
- در MySQL با Binary Logging فعال، مقدار سراسری `log_bin_trust_function_creators` باید `1` باشد تا Migrationهای دارای Trigger اجرا شوند. Web Installer این پیش‌نیاز را پیش از اجرای Migration بررسی می‌کند.
- کاربر دیتابیس باید مجوزهای DDL و ساخت Trigger روی دیتابیس برنامه را داشته باشد.
