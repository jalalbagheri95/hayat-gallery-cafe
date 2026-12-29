# طراحی دیتابیس MariaDB و MySQL

> وضعیت: پیش‌نویس طراحی برای تأیید پیش از شروع Sprintها
> نسخه هدف: MariaDB 10.6+ یا MySQL 8.0.16+
> واحد پول: همان مقدار و قالبی که مدیر در تنظیمات انتخاب می‌کند؛ مقدار پولی با `DECIMAL` ذخیره می‌شود.

## ۱. اصول طراحی

- MariaDB یا MySQL منبع حقیقت داده‌های برنامه است؛ React فقط از API استفاده می‌کند.
- اطلاعات ویرایش‌شده مدیر در جداول Draft ذخیره می‌شوند.
- سایت عمومی فقط یک Snapshot منتشرشده را می‌خواند.
- هر انتشار یک Revision مستقل و تغییرناپذیر ایجاد می‌کند.
- شناسه رکوردها UUID متنی استاندارد (ترجیحاً `CHAR(36)`) هستند تا مدل فعلی و Export/Import سازگار بماند.
- تمام جدول‌ها از `InnoDB`، Charset برابر `utf8mb4` و Collation مناسب استفاده می‌کنند.
- زمان‌ها در UTC ذخیره و در UI به منطقه زمانی نمایش تبدیل می‌شوند.
- قیمت‌ها `DECIMAL(12,2)` هستند؛ از `FLOAT` و `DOUBLE` برای مبلغ استفاده نمی‌شود.
- داده‌های ساختاریافته مانند `variants` و `design` به شکل JSON ذخیره می‌شوند. در MariaDB، نوع `JSON` در عمل Alias مبتنی بر `LONGTEXT` است؛ در MySQL نوع بومی JSON وجود دارد. صحت JSON در Backend و در صورت پشتیبانی با `JSON_VALID` کنترل می‌شود.
- DDL و تغییرات Schema فقط با Migration نسخه‌بندی‌شده انجام می‌شوند.

## ۲. مدل مفهومی

```text
admin_users ───────┐
                   ├── audit_logs
                   ├── menu_revisions
                   ├── media_files
                   └── published_by / uploaded_by

menu_categories 1 ───── N menu_products
       │                       │
       └──────── Draft ─────────┘
                    │
                    ▼
              Publishing Service
                    │
          ┌─────────┴─────────┐
          ▼                   ▼
     public_menu         menu_revisions
     (single current)    (append-only history)
```

## ۳. جداول اصلی

### ۳.۱ `admin_users`

مدیران مستقل از هر سرویس احراز هویت خارجی نگهداری می‌شوند. مدیر اولیه در نصب اولیه با ابزار Setup امن ایجاد می‌شود.

| ستون | نوع پیشنهادی | قاعده |
|---|---|---|
| `id` | `CHAR(36)` | PK |
| `email` | `VARCHAR(190)` | NOT NULL، Unique، normalized |
| `password_hash` | `VARCHAR(255)` | NOT NULL؛ فقط Hash |
| `display_name` | `VARCHAR(160)` | اختیاری |
| `is_active` | `TINYINT(1)` | NOT NULL، پیش‌فرض 1 |
| `last_login_at` | `DATETIME(6)` | Nullable، UTC |
| `password_changed_at` | `DATETIME(6)` | Nullable، UTC |
| `created_at` | `DATETIME(6)` | NOT NULL |
| `updated_at` | `DATETIME(6)` | NOT NULL |

رمز خام، Token ورود یا Session ID در این جدول ذخیره نمی‌شود. در نسخه اول نقش مدیر محدود به Admin است؛ طراحی Role/Permission چندسطحی برای توسعه آینده باز می‌ماند.

### ۳.۲ `auth_login_attempts`

برای محدودسازی تلاش ورود، دو Bucket با شناسه SHA-256 نگهداری می‌شود: یکی برای ایمیل نرمال‌شده و دیگری برای ترکیب ایمیل و IP. ایمیل و IP خام در این جدول ذخیره نمی‌شوند.

| ستون | نوع پیشنهادی | قاعده |
|---|---|---|
| `id` | `CHAR(64)` | PK؛ Hash Bucket |
| `attempts` | `INT UNSIGNED` | تعداد تلاش ناموفق در پنجره جاری |
| `window_started_at` | `DATETIME(6)` | شروع پنجره UTC |
| `blocked_until` | `DATETIME(6)` | Nullable؛ پایان قفل موقت |
| `updated_at` | `DATETIME(6)` | UTC؛ Index برای پاک‌سازی |

Index روی `blocked_until` و `updated_at` برای بررسی قفل و پاک‌سازی. پس از ورود موفق Bucketهای مربوطه حذف می‌شوند و رکوردهای قدیمی‌تر از یک روز به‌صورت دسته‌ای پاک می‌شوند.

### ۳.۳ `menu_categories` (Draft)

| ستون | نوع پیشنهادی | قاعده |
|---|---|---|
| `id` | `CHAR(36)` | PK |
| `name_fa` | `VARCHAR(180)` | حداقل یکی از نام‌های فارسی/انگلیسی غیرخالی |
| `name_en` | `VARCHAR(180)` | حداقل یکی از نام‌ها غیرخالی |
| `image_url` | `VARCHAR(2048)` | URL امن HTTPS یا مسیر محلی |
| `image_media_id` | `CHAR(36)` | FK اختیاری به `media_files.id` |
| `sort_order` | `INT` | NOT NULL، پیش‌فرض 0 |
| `is_active` | `TINYINT(1)` | NOT NULL، پیش‌فرض 1 |
| `created_at` / `updated_at` | `DATETIME(6)` | UTC |

Index فعلی: `(is_active, sort_order, created_at)`. حذف دسته‌ای که محصول وابسته دارد در API با `409 Conflict` رد می‌شود و Foreign Key نیز از حذف هم‌زمان ناخواسته جلوگیری می‌کند.

### ۳.۴ `menu_products` (Draft)

| ستون | نوع پیشنهادی | قاعده |
|---|---|---|
| `id` | `CHAR(36)` | PK |
| `category_id` | `CHAR(36)` | FK به دسته‌بندی؛ حذف دسته با سیاست کنترل‌شده و ترجیحاً منع حذف تا تعیین تکلیف محصول |
| `name_fa` / `name_en` | `VARCHAR(180)` | حداقل یکی غیرخالی |
| `description_fa` / `description_en` | `TEXT` | مقدار خالی مجاز |
| `price` | `DECIMAL(12,2)` | Nullable، غیرمنفی |
| `image_url` | `VARCHAR(2048)` | URL امن HTTPS یا مسیر محلی |
| `image_media_id` | `CHAR(36)` | FK اختیاری به `media_files.id` |
| `variants_json` | `LONGTEXT` | JSON Array؛ هر Variant نام فارسی/انگلیسی و قیمت غیرمنفی دارد |
| `is_available` | `TINYINT(1)` | وضعیت موجودی/ارائه |
| `is_active` | `TINYINT(1)` | فعال بودن در منو |
| `is_featured` | `TINYINT(1)` | نمایش ویژه در خانه |
| `sort_order` | `INT` | ترتیب در دسته |
| `created_at` / `updated_at` | `DATETIME(6)` | UTC |

Indexهای فعلی: `(category_id, is_active, sort_order, created_at)` و `(is_active, is_featured, sort_order)`.

`variants_json` باید در Backend به‌صورت ساختاریافته اعتبارسنجی شود؛ JSON معتبر به‌تنهایی کافی نیست.

### ۳.۵ `menu_settings` (Draft)

نسخه اول یک رکورد تنظیمات فعال دارد (`id = 1`). ساختار فیلدها از `MenuSettings` فعلی حفظ می‌شود:

| ستون | نوع پیشنهادی | توضیح |
|---|---|---|
| `id` | `TINYINT UNSIGNED` | PK و مقدار ثابت 1 |
| `cafe_name_fa`, `cafe_name_en` | `VARCHAR(160)` | نام کافه |
| `tagline_fa`, `tagline_en` | `VARCHAR(240)` | شعار |
| `address_fa`, `address_en` | `VARCHAR(400)` | آدرس |
| `logo_url`, `hero_image_url`, `hero_video_url` | `VARCHAR(2048)` | مسیر محلی یا HTTPS |
| `gallery_image_1_url`, `gallery_image_2_url` | `VARCHAR(2048)` | مسیر محلی یا HTTPS |
| `logo_media_id`, `hero_image_media_id`, `hero_video_media_id` | `CHAR(36)` | FK اختیاری به Media با نوع متناظر |
| `gallery_image_1_media_id`, `gallery_image_2_media_id` | `CHAR(36)` | FK اختیاری به Media از نوع image |
| `currency` | `VARCHAR(16)` | برچسب واحد پول |
| `default_language` | `VARCHAR(2)` | فقط `fa` یا `en` |
| `show_prices` | `TINYINT(1)` | نمایش قیمت |
| `design_json` | `LONGTEXT` | تنظیمات رنگ، فونت، تایپوگرافی، Layout و Home |
| `updated_at` | `DATETIME(6)` | UTC |

محتوای `design_json` از ساختار فعلی `DesignSettings` پیروی می‌کند: `colors`, `fonts`, `typography`, `layout`, `homepage`, `defaultTheme` و `allowThemeToggle`. مقادیر باید در Backend با Allowlist و محدوده‌های عددی مشابه قواعد فعلی `mergeDesign()` کنترل شوند.

برای URLهای Hero video یا Embed خارجی، فقط HTTPS و Host/Providerهای مجاز پذیرفته می‌شوند. رسانه‌های آپلودی باید با `media_id` ارجاع داده شوند، نه با Data URL حجیم.

### ۳.۶ `media_files`

| ستون | نوع پیشنهادی | توضیح |
|---|---|---|
| `id` | `CHAR(36)` | PK |
| `original_name` | `VARCHAR(255)` | نام اصلی فقط برای نمایش |
| `stored_name` | `VARCHAR(120)` | نام تصادفی و یکتا روی دیسک |
| `relative_path` | `VARCHAR(500)` | مسیر نسبی داخل `uploads/` |
| `public_url` | `VARCHAR(2048)` | مسیر عمومی محلی؛ URL مطلق ترجیح داده نمی‌شود |
| `media_type` | `VARCHAR(20)` | `image`, `video` یا `font` |
| `mime_type` | `VARCHAR(120)` | MIME تشخیص‌داده‌شده با `finfo` |
| `extension` | `VARCHAR(12)` | پسوند Allowlist شده |
| `file_size` | `BIGINT UNSIGNED` | حجم بایت |
| `sha256` | `CHAR(64)` | checksum |
| `width` / `height` | `INT UNSIGNED` | ابعاد تصویر در صورت دسترسی |
| `uploaded_by` | `CHAR(36)` | FK به مدیر |
| `created_at` | `DATETIME(6)` | UTC |
| `deleted_at` | `DATETIME(6)` | Nullable؛ حذف نرم |

Index: `(media_type, created_at)` و Unique روی `relative_path` و `stored_name`. مسیر واقعی هرگز از نام فایل ارسالی کاربر ساخته نمی‌شود. حذف رسانه نرم است و فایل فیزیکی نگه داشته می‌شود تا Snapshot عمومی یا Revision تاریخی دچار لینک شکسته نشود.

### ۳.۷ `public_menu`

یک رکورد فعال برای آخرین نسخه عمومی؛ در نصب تازه تا اولین Publish وجود ندارد:

| ستون | نوع پیشنهادی | توضیح |
|---|---|---|
| `id` | `TINYINT UNSIGNED` | PK، مقدار ثابت 1 |
| `revision_id` | `BIGINT UNSIGNED` | FK به Revision جاری |
| `snapshot_json` | `LONGTEXT` | Snapshot عمومی شامل دسته‌ها/محصولات فعال و تنظیمات |
| `snapshot_sha256` | `CHAR(64)` | Hash Snapshot عمومی؛ پیش از ارائه به مرورگر بررسی می‌شود |
| `published_at` | `DATETIME(6)` | UTC |
| `published_by` | `CHAR(36)` | FK به مدیر، Nullable در صورت حذف مدیر |

این جدول تنها منبع داده API عمومی است. Endpoint عمومی نباید با Join کردن جداول Draft داده منتشرنشده را برگرداند.

### ۳.۸ `menu_revisions`

| ستون | نوع پیشنهادی | توضیح |
|---|---|---|
| `id` | `BIGINT UNSIGNED AUTO_INCREMENT` | PK و شماره ترتیبی یکتا |
| `version_label` | `VARCHAR(40)` | برچسب نمایشی یکتا برای هر انتشار |
| `summary` | `VARCHAR(500)` | خلاصه انتشار |
| `snapshot_json` | `LONGTEXT` | Snapshot کامل Draft همان لحظه، شامل موارد غیرفعال |
| `snapshot_sha256` | `CHAR(64)` | Hash محتوای Snapshot برای بررسی یکپارچگی |
| `draft_version` | `BIGINT UNSIGNED` | نسخه Draft هنگام انتشار |
| `schema_version` | `INT UNSIGNED` | نسخه Schema هنگام انتشار |
| `published_by` | `CHAR(36)` | FK به مدیر |
| `published_at` | `DATETIME(6)` | UTC |

Revisionها Append-only هستند و Trigger دیتابیس هرگونه UPDATE/DELETE را رد می‌کند. Hash هنگام خواندن Revision نیز بررسی می‌شود. هیچ API عادی برای ویرایش یا حذف Revision وجود ندارد. شماره `id` به‌عنوان ترتیب قطعی استفاده می‌شود؛ از `MAX(version)+1` بدون قفل استفاده نمی‌شود.

### ۳.۹ `audit_logs`

| ستون | نوع پیشنهادی | توضیح |
|---|---|---|
| `id` | `BIGINT UNSIGNED AUTO_INCREMENT` | PK |
| `actor_id` | `CHAR(36)` | FK nullable؛ برای رویداد سیستمی خالی |
| `action` | `VARCHAR(100)` | نام عملیات |
| `target_type` | `VARCHAR(80)` | نوع هدف |
| `target_id` | `VARCHAR(100)` | شناسه هدف |
| `ip_hash` | `CHAR(64)` | در صورت نیاز Hash IP به‌جای نگهداری خام |
| `metadata_json` | `LONGTEXT` | فقط metadata غیرحساس؛ بدون رمز، Token یا Secret |
| `created_at` | `DATETIME(6)` | UTC |

Indexهای پیشنهادی: `(created_at)`, `(actor_id, created_at)`, `(action, created_at)`. این جدول برای Audit است، نه ذخیره متن کامل درخواست‌ها.

### ۳.۱۰ جداول سیستمی

| جدول | کاربرد |
|---|---|
| `schema_migrations` | نام Migration، checksum، زمان و نتیجه اجرا |
| `system_state` | نسخه نصب‌شده، Schema version، `draft_version`، قفل Update و وضعیت عملیات |
| `system_updates` | تاریخچه بررسی Manifest، سازگاری، دریافت بسته، SHA-256 و خطاهای Update |
| `system_releases` | تاریخچه نسخه‌های نصب‌شده و نتیجه Update/Rollback؛ نسخه اولیه در Migration 007 ثبت می‌شود |
| `backup_records` | شناسه، نوع، حجم، checksum، زمان و وضعیت بک‌آپ؛ بدون ذخیره رمز |

`schema_migrations` در Sprint 1 ایجاد و `system_updates` و `system_releases` در Migration 007 ساخته می‌شوند. `backup_records` در Sprint 9 اضافه می‌شود. نسخه Schema فعلی پس از Migration 007 برابر 7 است.

## ۴. Draft و Published: تضمین جداسازی

جداول `menu_categories`, `menu_products` و `menu_settings` همیشه نماینده Draft فعلی هستند. هر ذخیره پنل فقط این جداول را تغییر می‌دهد.

هر تغییر در `menu_categories`, `menu_products` یا `menu_settings` توسط Trigger دیتابیس مقدار `system_state.draft_version` را افزایش می‌دهد. Publish و Restore ابتدا ردیف `system_state` را با `SELECT ... FOR UPDATE` قفل می‌کنند؛ بنابراین تغییر هم‌زمان Draft تا پایان عملیات منتظر می‌ماند.

انتشار باید:

1. یک Transaction جدید باز کند.
2. رکورد قفل انتشار در `system_state` را با `SELECT ... FOR UPDATE` قفل و `expected_draft_version` و `expected_revision_id` ارسالی را مقایسه کند.
3. تنظیمات، دسته‌بندی‌ها و محصولات Draft را بخواند.
4. روابط، فعال بودن دسته، قیمت، Variantها و Media referenceها را اعتبارسنجی کند.
5. Snapshot کامل و نرمال‌شده تولید کند.
6. Snapshot را در `menu_revisions` درج کند.
7. رکورد یگانه `public_menu` را به Revision جدید متصل و Snapshot عمومی فیلترشده را به‌روزرسانی کند.
8. Transaction را Commit کند.

اگر هر مرحله شکست خورد، Rollback انجام می‌شود و Snapshot عمومی قبلی باقی می‌ماند. Cache API عمومی بر اساس `revision_id` یا ETag جدید Invalid می‌شود.

### Restore محتوا

Restore از Revision قدیمی، Snapshot کامل آن را با اعتبارسنجی کامل در جداول Draft جایگزین می‌کند. `public_menu` تغییر نمی‌کند. Restore با `expected_draft_version` از بازنویسی تغییرات هم‌زمان جلوگیری می‌کند. پس از بازبینی، مدیر باید Publish بزند؛ در نتیجه یک Revision تازه ساخته می‌شود و تاریخچه قبلی حفظ می‌شود.

## ۵. روابط و سیاست حذف

- هر Product به صفر یا یک Category مرتبط است؛ رفتار حذف Category باید در Backend صریح باشد. پیشنهاد: تا وقتی Product فعال وابسته وجود دارد حذف سخت ممنوع و انتقال/غیرفعال‌سازی انجام شود.
- Media مورد استفاده در Settings، Product یا Category نباید حذف فیزیکی شود. ابتدا وابستگی‌ها بررسی و در صورت نیاز فقط به حالت حذف‌شده/بدون ارجاع منتقل شود.
- Revisionها Snapshot مستقل دارند و برای نمایش تاریخی به ردیف‌های جاری Draft وابسته نیستند.
- حذف مدیر نباید `published_by` و `uploaded_by` را به‌صورت آبشاری حذف کند؛ FK مناسب و مقدار Nullable انتخاب شود.
- حذف فیزیکی Audit و Revision در UI مدیریتی ارائه نمی‌شود.

## ۶. Index، صحت داده و هم‌زمانی

- تمام FKها Index مناسب دارند.
- Email پس از trim و lowercase نرمال و Unique می‌شود.
- `price >= 0` و `variant.price >= 0` در Backend کنترل می‌شود؛ در صورت امکان Constraint DB نیز اضافه شود.
- JSONها هم در Backend و هم با `JSON_VALID` (در صورت رفتار سازگار نسخه مقصد) کنترل می‌شوند.
- تاریخ‌ها UTC و با دقت `DATETIME(6)` ثبت می‌شوند.
- ترتیب محصولات درون Category و ترتیب Categoryها با Indexهای ترکیبی پشتیبانی می‌شود.
- عملیات Publish با قفل سطری سریالی می‌شود؛ عملیات Draft هم باید در برابر به‌روزرسانی هم‌زمان قابل تشخیص باشد (نسخه رکورد/`updated_at` و پاسخ `409 Conflict`).
- Migrationها دارای شناسه ترتیبی، checksum و ثبت نتیجه‌اند؛ اجرای مجدد یک Migration موفق باید بی‌اثر باشد.

## ۷. Migration و نسخه Schema

- Migrationها فقط به جلو اجرا می‌شوند و در `database/migrations/` نگهداری می‌شوند.
- هر Migration یک نسخه یکتا و وابستگی روشن دارد.
- Migration نباید هنگام درخواست عمومی سایت اجرا شود؛ فقط Installer یا Updater آن را اجرا می‌کند.
- از DDLهای غیرقابل Transaction در MariaDB آگاه باشیم. شکست Migration با Restore دیتابیس قبل از Update جبران می‌شود، نه با فرض اینکه `ROLLBACK` همه DDL را برمی‌گرداند.
- نسخه Schema نصب‌شده در `system_state` ثبت می‌شود و Release حداقل/حداکثر Schema سازگار خود را اعلام می‌کند.
- در حال حاضر هیچ داده Live برای انتقال وجود ندارد؛ بنابراین Schema جدید مبنا خواهد بود و `supabase/schema.sql` صرفاً مرجع استخراج فیلدها و رفتار فعلی است، نه Migration قابل اجرا در MariaDB.

## ۸. API و سطح دسترسی داده

| داده | Public API | Admin API |
|---|---:|---:|
| آخرین Snapshot منتشرشده | خواندن | خواندن |
| Draft محصول/دسته/تنظیمات | ممنوع | خواندن/نوشتن |
| Revisionها | ممنوع | خواندن |
| Restore به Draft | ممنوع | مجاز با مجوز |
| انتشار | ممنوع | مجاز با CSRF و مجوز |
| کاربران مدیر | ممنوع | فقط عملیات مجاز |
| Media metadata خصوصی | ممنوع | مجاز |
| System/Backup/Update | ممنوع | فقط مدیر احرازشده |

## ۹. داده‌های فعلی که باید پوشش داده شوند

مدل فعلی TypeScript شامل این موارد است و نباید در بازطراحی از قلم بیفتد:

- Category: شناسه، نام فارسی/انگلیسی، تصویر، ترتیب و فعال بودن.
- Product: Category، نام و توضیح دو زبانه، قیمت، تصویر، Variants، موجودی، فعال/ویژه بودن و ترتیب.
- Settings: نام و شعار کافه، آدرس، لوگو، Hero image/video، دو تصویر گالری، واحد پول، زبان پیش‌فرض، نمایش قیمت و Design settings.
- Design settings: تم، اجازه تغییر تم، رنگ‌های دو تم، خانواده فونت‌ها و URL فونت سفارشی، تایپوگرافی، Layout و تنظیمات Home.
- Snapshot: Settings + Categories + Products + زمان انتشار.
- Revision: شماره، خلاصه، Snapshot، زمان و مدیر منتشرکننده.

پیش از طراحی Migration نهایی، Feature Inventory و تست‌های Sprint 0 باید فیلدهای استفاده‌شده در تمام فرم‌های پنل را با این مدل تطبیق دهند.

## ۱۰. معیار پذیرش دیتابیس

- تمام جداول در MariaDB تازه از صفر نصب می‌شوند.
- Draft و Published کاملاً مستقل‌اند.
- انتشار ناموفق هیچ تغییری در Public Snapshot نمی‌دهد.
- Revisionها Append-only هستند و Restore به Draft انجام می‌شود.
- تمام روابط و Media references معتبرند.
- قیمت‌ها Decimal و زمان‌ها UTC هستند.
- Migration runner نسخه و checksum را ثبت و از اجرای دوباره جلوگیری می‌کند.
- هیچ جدول یا Policy وابسته به `auth.users`, `auth.uid()`, `storage.objects` یا PostgreSQL باقی نمی‌ماند.
