# ممیزی سازگاری MariaDB و MySQL

**پروژه:** Hayat Gallery Café
**مرحله:** ۱ از ۴، ممیزی و برنامه‌ریزی
**وضعیت:** پیش‌نویس برای تأیید
**دامنه نسخه هدف:** MariaDB 10.6+ و MySQL 8.0.16+

## ۱. نتیجه اجرایی

پشتیبانی هم‌زمان از MariaDB و MySQL با حفظ یک Backend و یک مجموعه Migration امکان‌پذیر است. اتصال PDO فعلی از درایور `pdo_mysql` و DSN عمومی `mysql:` استفاده می‌کند و به تغییر اساسی نیاز ندارد. بخش عمده SQL فعال نیز از قابلیت‌های مشترک دو موتور استفاده می‌کند.

با این حال، وضعیت فعلی را نمی‌توان سازگار با MySQL اعلام کرد. Installer فقط MariaDB را می‌پذیرد، فراداده Release حداقل نسخه MariaDB را ثبت می‌کند، منطق Update نوع موتور را تشخیص نمی‌دهد و رابط مدیریت در چند نقطه MariaDB را به‌صورت ثابت نمایش می‌دهد. تست یکپارچه روی هر دو Engine در مرحله سوم اجرا و با موفقیت تکمیل شد؛ جزئیات نتیجه در انتهای این سند ثبت شده است.

## ۲. تصمیم‌های مبنا

| موضوع | تصمیم |
|---|---|
| موتورهای پشتیبانی‌شده | MariaDB و MySQL |
| حداقل MariaDB | 10.6.0 |
| حداقل MySQL | 8.0.16 |
| اتصال | PDO MySQL مشترک |
| Backend | یک پیاده‌سازی مشترک |
| Schema و Migration | یک مجموعه مشترک؛ شاخه جدا فقط در صورت اثبات ضرورت |
| Restore بین دو موتور متفاوت | در دامنه این مرحله تضمین نمی‌شود؛ Restore روی همان موتور مبدأ هدف آزمون است |
| محیط آزمایش | دیتابیس‌های مستقل و دورریختنی؛ هرگز Production |

حداقل MySQL برابر 8.0.16 انتخاب شده، چون از این نسخه به بعد MySQL محدودیت‌های `CHECK` را اعمال می‌کند. MySQL 8.0.34 هاست آزمایشی از نظر شماره نسخه در بازه هدف قرار می‌گیرد؛ سازگاری برنامه فقط پس از عبور از تست‌های مرحله سوم تأیید خواهد شد.

## ۳. یافته‌های کد

### ۳.۱ اتصال و تشخیص موتور

- `backend/app/Core/Database/DatabaseConnection.php` از PDO MySQL و DSN عمومی استفاده می‌کند؛ برای هر دو موتور مناسب است.
- اتصال پس از برقراری، نوع موتور و نسخه را به یک ساختار مرکزی و قابل استفاده در Installer، Health و Updater ارائه نمی‌کند.
- Installer در `installer/index.php` وجود عبارت `mariadb` در `SELECT VERSION()` را اجباری می‌کند و MySQL را رد می‌کند.
- تشخیص نسخه MariaDB در Installer پیشوندهای سازگاری بعضی نسخه‌ها را با Regex اختصاصی مدیریت می‌کند؛ این منطق باید به تشخیص مرکزی موتور/نسخه منتقل شود.

### ۳.۲ Migrationها و SQL

هشت Migration فعال در `backend/database/migrations/` بررسی شدند. موارد زیر در هر دو موتور هدف قابل استفاده‌اند:

- InnoDB، کلید خارجی، Index و `utf8mb4_unicode_ci`
- `DATETIME(6)` و توابع زمانی با دقت میکروثانیه
- `CHECK` از MariaDB 10.6 و MySQL 8.0.16 به بعد
- `JSON_VALID` برای ستون‌های متنی حاوی JSON
- `INSERT IGNORE` و `INSERT ... ON DUPLICATE KEY UPDATE`
- Triggerهای ساده و `SIGNAL SQLSTATE '45000'`
- `ALTER TABLE` و تغییر Constraint/Column

در ممیزی ایستا، وابستگی قطعی به نوع داده یا دستور اختصاصی MariaDB در هشت Migration پیدا نشد. این نتیجه جایگزین اجرای واقعی Migration روی MySQL نیست.

نکات قابل پیگیری:

1. `VALUES(column)` در برخی Queryهای `ON DUPLICATE KEY UPDATE` از MySQL 8.0.20 به بعد Deprecated است، اما در MySQL 8.0.34 همچنان کار می‌کند. در صورت تغییر باید نحو جایگزین با MariaDB 10.6 نیز آزموده شود.
2. DDL در هر دو موتور می‌تواند Implicit Commit داشته باشد؛ رفتار فعلی MigrationRunner باید برای هر دو موتور مستند و تست شود.
3. Collation مشترک فعلی `utf8mb4_unicode_ci` حفظ شود؛ استفاده از Collationهای اختصاصی هر موتور در Schema مشترک ممنوع باشد مگر با تصمیم صریح.

### ۳.۳ منطق Update و Manifest

- Manifest فعلی فقط `min_mariadb` دارد.
- `ReleaseManifestVerifier` وجود `min_mariadb` را اجباری می‌کند.
- `UpdateService` نسخه دیتابیس را بدون تشخیص موتور مقایسه می‌کند؛ بنابراین MySQL 8 با حداقل MariaDB مقایسه اشتباه خواهد شد.
- Regex فعلی Update برای نسخه‌هایی با پیشوند سازگاری MariaDB مانند `5.5.5-10.x.y-MariaDB` ممکن است `5.5.5` را به‌عنوان نسخه واقعی استخراج کند.
- نوع موتور و حداقل نسخه آن باید در پاسخ Health/Update و UI منعکس شود.

### ۳.۴ Backup و Restore

- Exporter و Importer از دستورهای `SHOW FULL TABLES`, `SHOW CREATE`, `SHOW COLUMNS`, `SHOW TRIGGERS` و DDL عمومی استفاده می‌کنند که در هر دو موتور موجودند.
- متن خطای Exporter به MariaDB اشاره ثابت دارد و باید عمومی شود.
- خروجی `SHOW CREATE`، Collationها، تعریف Trigger و جزئیات View ممکن است بین دو موتور تفاوت داشته باشد.
- در این پروژه، پشتیبانی از Backup/Restore روی هر موتور به‌صورت مستقل لازم است؛ Restore یک Backup از MariaDB روی MySQL یا برعکس تا زمان طراحی تبدیل Schema تضمین نمی‌شود.
- بهتر است فراداده Backup نوع موتور و نسخه مبدأ را ثبت کند و Restore بین دو موتور را در صورت عدم پشتیبانی با خطای روشن متوقف کند.

### ۳.۵ رابط کاربری و مستندات

ارجاعات ثابت به MariaDB در موارد زیر باید در مرحله چهارم بازبینی شوند:

- `src/App.tsx`، وضعیت اتصال، نسخه دیتابیس، پیام سازگاری Update و توضیحات Backup
- `src/types.ts`، نوع داده `UpdateCheck` و فیلد `min_mariadb`
- `README.md`، `README.fa.md` و `backend/README.md`
- `START-HERE.fa.html`، `AGENTS.md` و اسناد معماری/Schema/Release
- `scripts/package-release.mjs` و راهنمای نصب Beta

## ۴. ریسک‌ها و کنترل‌ها

| ریسک | کنترل لازم |
|---|---|
| اختلاف خروجی `SHOW CREATE` | تست Export/Restore مستقل روی هر موتور |
| تفاوت نسخه در رشته `SELECT VERSION()` | تشخیص موتور با `VERSION()` و `@@version_comment` و Parser مستقل |
| تفاوت رفتار CHECK و Trigger | تست Schema و تست منفی Constraintها روی هر دو موتور |
| تفاوت SQL mode پیش‌فرض | اجرای تست‌ها با SQL mode پیش‌فرض و ثبت آن در گزارش |
| ناسازگاری Update | Manifest دارای حداقل نسخه مستقل برای هر موتور و تست امضا/سازگاری |
| Restore اشتباه بین دو موتور | ثبت Engine در Backup و رد Restore بین‌موتوری تا زمان پشتیبانی صریح |
| تفاوت‌های نسخه‌ای | تست حداقل نسخه‌های مصوب، نه فقط جدیدترین نسخه‌ها |

## ۵. برنامه اجرای مراحل بعد

### مرحله ۲: لایه سازگاری و اصلاح کد

1. افزودن تشخیص مرکزی Engine و Version.
2. ارائه اطلاعات دیتابیس از Health و System Status.
3. اصلاح منطق Update و فراداده Manifest برای حداقل نسخه مستقل MariaDB/MySQL، با حفظ خواندن Manifestهای قدیمی.
4. اصلاح SQL یا Migration فقط در مواردی که تست یا شواهد ناسازگاری را اثبات کند.
5. ثبت Engine و Version در فراداده Backup و جلوگیری از Restore بین‌موتوری ناخواسته.
6. عمومی‌سازی پیام‌ها و کامنت‌های وابسته به MariaDB در Backend.

### مرحله ۳: تست دو موتوره

1. راه‌اندازی دیتابیس‌های Docker مستقل برای MariaDB 10.6 و MySQL 8.0.16 یا نسخه دقیق حداقل قابل اجرا.
2. اجرای همه Migrationها از دیتابیس خالی.
3. اجرای تست‌های مثبت و منفی CRUD، Constraint، Trigger، Transaction و Locking.
4. اجرای تست API، Auth، Publishing، Media، Backup/Restore و Update/Rollback روی هر دو موتور.
5. اجرای تست Backup/Restore درون همان موتور و تست رد Restore بین دو موتور.
6. ثبت نسخه دقیق Engine و نتیجه هر تست؛ هر شکست به مرحله برنامه‌ریزی/اصلاح برمی‌گردد.

### مرحله ۴: Installer و مستندات

1. پذیرش MariaDB 10.6+ و MySQL 8.0.16+ در Installer.
2. تشخیص Engine و Version با `DatabasePlatform` مشترک Backend و نمایش خطای نسخه نامعتبر.
3. بررسی `log_bin` و `log_bin_trust_function_creators` در MySQL پیش از Migration؛ توقف امن با پیام مشخص در صورت نیاز به تنظیم سرور.
4. اصلاح Release Manifest، راهنمای نصب و پیش‌نیازهای بسته.
5. اصلاح نام‌گذاری UI و مستندات عمومی.
6. ساخت بسته Install/Update و تست نصب تازه مرورگری روی هر دو موتور و سپس تست میدانی روی cPanel.

## ۶. معیار پذیرش ممیزی

- همه مسیرهای فعال وابسته به MariaDB شناسایی شده باشند.
- حداقل نسخه‌ها و محدوده Backup/Restore روشن باشند.
- هیچ تغییر اجرایی در این مرحله اعمال نشده باشد.
- برنامه مرحله‌های ۲ تا ۴ قابل اجرا و قابل آزمون باشد.

**نتیجه ممیزی:** از نظر معماری، پشتیبانی مشترک عملی است. مهم‌ترین کارها تشخیص Engine، اصلاح قرارداد Release/Update، اعتبارسنجی Backup/Restore و افزودن تست‌های واقعی MySQL هستند. تأیید نهایی پشتیبانی منوط به موفقیت مرحله سوم است.


## وضعیت اجرای ممیزی در ۲۹ دسامبر ۲۰۲۶

### مرحله ۳: تست دو موتوره — تکمیل‌شده

| Engine | Version | Migrationها | API | Backup/Restore | Update/Rollback | نتیجه |
|---|---:|---|---|---|---|---|
| MariaDB | 10.6.28 | ۸ از ۸ | PASS | PASS | PASS | PASS |
| MySQL | 8.0.34 | ۸ از ۸ | PASS | PASS | PASS | PASS |

تست‌ها در دیتابیس‌های کاملاً ایزوله Docker اجرا شدند. MySQL با `log_bin_trust_function_creators=1` برای اجرای Migrationهای Triggerدار پیکربندی شد. همه کانتینرها و Volumeهای تست پس از اجرا حذف شدند.

### مرحله ۴: تغییرات اجرایی Installer و بسته — در حال انجام

- Installer از `DatabasePlatform` برای تشخیص MariaDB/MySQL استفاده می‌کند و حداقل نسخه هر موتور را مستقل بررسی می‌کند.
- در MySQL، اگر Binary Logging فعال و `log_bin_trust_function_creators=0` باشد، Installer پیش از ایجاد state یا اجرای Migration متوقف می‌شود.
- راهنمای نصب و README بسته برای هر دو Engine به‌روز شده‌اند.
- تست HTTP نصب تازه روی PHP built-in server با دیتابیس‌های ایزوله هر دو Engine تکمیل و موفق شد. تست Apache/.htaccess و نصب میدانی روی cPanel هنوز باقی است؛ تست Docker جایگزین تست واقعی cPanel نیست.

### نتایج تست HTTP Installer

| Engine | سناریو | نتیجه |
|---|---|---|
| MariaDB 10.6.28 | نصب تازه، اجرای Migrationها، ساخت مدیر و قفل مجدد Installer | PASS؛ Schema 8، یک مدیر، پاسخ 410 پس از نصب |
| MySQL 8.0.34 | Binary Logging روشن و `log_bin_trust_function_creators=0` | PASS؛ Installer پیش از ساخت state یا اجرای Migration نصب را رد کرد |
| MySQL 8.0.34 | پس از فعال‌سازی متغیر موردنیاز روی سرور آزمایشی، نصب تازه | PASS؛ Schema 8، یک مدیر، پاسخ 410 پس از نصب |

این تست‌ها روی PHP 8.5.14 و PHP built-in server انجام شدند؛ بنابراین سازگاری Apache/cPanel، سیاست‌های `.htaccess` و مجوزهای واقعی هاست هنوز تأیید نشده‌اند.
