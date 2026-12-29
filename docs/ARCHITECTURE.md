# معماری فنی Hayat Gallery Café

> وضعیت: پیش‌نویس طراحی برای تأیید پیش از شروع Sprintها
> دامنه: معماری محصول، Backend، Frontend، استقرار و مرزبندی ماژول‌ها

## ۱. هدف و اصول پایه

هدف، ارائه یک برنامه مستقل با React، PHP و MariaDB/MySQL است؛ بدون بازطراحی غیرضروری رابط کاربری و با حفظ رفتارهای فعلی محصول.

اصول الزام‌آور:

1. حداقل نسخه PHP برابر **8.3** است؛ کد باید با نسخه‌های بالاتر نیز سازگار باشد.
2. پایگاه داده **MariaDB 10.6+ یا MySQL 8.0.16+** و دسترسی دیتابیس از طریق PDO است.
3. رابط فعلی React 19، TypeScript و Vite حفظ می‌شود. تغییرات UI فقط برای اتصال به API یا اصلاح ضروری رفتار انجام می‌شوند.
4. Backend یک **Modular Monolith** است؛ نه Microservices و نه وابسته به یک Framework سنگین.
5. فرانت‌اند برای داده‌های سایت از API استفاده می‌کند. هیچ اتصال مستقیم دیتابیس یا دسترسی مستقیم به داده Draft از مرورگر وجود ندارد.
6. تغییرات مدیر ابتدا در Draft ذخیره می‌شوند. سایت عمومی فقط آخرین Snapshot منتشرشده را می‌خواند.
7. کد برنامه، API، تنظیمات و داده‌های لازم برای اجرا در هاست زیر `public_html` قرار می‌گیرند؛ محدودیت دسترسی با تنظیمات وب‌سرور و مجوز فایل اعمال می‌شود.
8. فایل‌های رسانه‌ای در `uploads/` نگهداری و مشخصات و مسیر آن‌ها در دیتابیس ثبت می‌شود.
9. Update نرم‌افزار، انتشار محتوای سایت و Backup/Restore سه گردش کار مستقل هستند.
10. هیچ راز، رمز دیتابیس، کلید خصوصی امضا یا فایل Backup نباید در بسته Release عمومی قرار گیرد.

## ۲. فناوری‌ها و حداقل محیط اجرا

| لایه | انتخاب |
|---|---|
| Frontend | React 19 + TypeScript + Vite |
| Backend | PHP 8.3+ |
| Database | MariaDB 10.6+ / MySQL 8.0.16+ |
| Database access | PDO و Prepared Statements |
| API | REST با JSON و مسیر هم‌مبدأ |
| Authentication | PHP Sessions سمت سرور |
| Password hashing | `password_hash()` با Argon2id در صورت پشتیبانی؛ در غیر این صورت bcrypt |
| Media | فایل‌سیستم محلی در `uploads/` |
| Web hosting | Apache/cPanel و `public_html` |
| Release distribution | GitHub Releases با بسته اعتبارسنجی‌شده |

نسخه واقعی PHP، MariaDB/MySQL، Apache، محدودیت‌های `upload_max_filesize` و `post_max_size`، دسترسی نوشتن و وجود Extensionهای `pdo_mysql`, `fileinfo`, `openssl`, `zip` و `mbstring` در Sprint 0 ثبت می‌شوند. در صورت نبود Extension ضروری، نصب باید با خطای روشن متوقف شود.

## ۳. نمای کلی معماری

```text
Browser
  ├── React public site ───── GET /api/v1/menu
  └── React admin panel ───── /api/v1/admin/*
                                  │
                                  ▼
                         PHP API Front Controller
                                  │
                    Router / Middleware / Validation
                                  │
                    Application Services / Modules
                         │                 │
                         ▼                 ▼
                      PDO / DB        Local File Storage
                         │                 │
                         ▼                 ▼
                      MariaDB / MySQL  public_html/uploads
```

تمام درخواست‌های API از همان دامنه و از مسیر `/api/v1` ارسال می‌شوند. در حالت عادی CORS باز نمی‌شود. API عمومی فقط Snapshot منتشرشده را ارائه می‌دهد؛ API مدیریتی Session، مجوز و CSRF را بررسی می‌کند.

## ۴. مدیریت حساب مدیران

تمام مدیران فعلی در جدول `admin_users` با سطح دسترسی یکسان نگهداری می‌شوند. مدیر احراز هویت‌شده می‌تواند پروفایل خود (نام نمایشی و ایمیل) را فقط پس از ارائه رمز فعلی تغییر دهد، رمز خود را با ارائه رمز فعلی عوض کند و حساب مدیر دیگری بسازد. ایمیل در سطح دیتابیس یکتا است و رمزها فقط به‌صورت hash ذخیره می‌شوند. APIهای تغییر پروفایل و رمز، CSRF را بررسی و پس از تغییر امنیتی توکن نشست را می‌چرخانند. زمان آخرین تغییر رمز در نشست ثبت و برای همه مسیرهای مدیریتی با مقدار دیتابیس مقایسه می‌شود؛ بنابراین تغییر رمز، نشست‌های قبلی سایر دستگاه‌ها را نیز نامعتبر می‌کند. ایجاد مدیر جدید نیز نیازمند نشست معتبر و CSRF است. در نسخه 1.2.4 نقش یا سطح دسترسی جداگانه‌ای تعریف نشده است؛ همه مدیران اختیارات یکسان دارند.

## ۵. ساختار مخزن و ساختار نصب

### ۵.۱ ساختار توسعه در مخزن

ساختار فعلی Vite تا حد امکان حفظ می‌شود تا مهاجرت UI کم‌ریسک باشد. Backend و اسناد به آن اضافه می‌شوند:

```text
hayat-gallery-cafe/
├── src/                         # React و TypeScript فعلی
│   ├── components/              # در صورت استخراج تدریجی
│   ├── services/api/             # API client و قراردادهای پاسخ
│   ├── hooks/
│   └── types/
├── public/                      # فایل‌های ثابت همراه Build
├── backend/
│   ├── public/api/index.php      # Front Controller برای API
│   ├── app/bootstrap.php         # Bootstrap و Autoload
│   ├── app/
│   │   ├── Core/
│   │   └── Modules/
│   ├── config/
│   ├── database/migrations/
│   ├── uploads/.htaccess       # قواعد جلوگیری از اجرای اسکریپت
│   └── tests/
├── docs/                         # مستندات توسعه؛ export-ignore
├── design-preview/               # پیش‌نمایش مستقل فعلی
├── .github/workflows/
├── package.json
└── ...
```

ساختار Backend در Sprint 1 تثبیت شده است. بسته نصب، `public/api/` را به `public_html/api/` و `app/`, `config/`, `database/` و `bin/` را به مسیرهای هم‌نام زیر `public_html` نگاشت می‌کند.

### ۴.۲ ساختار نصب زیر `public_html`

```text
public_html/
├── index.html                    # خروجی React/Vite
├── assets/                       # فایل‌های hash شده Build
├── brand/                        # دارایی‌های ثابت عمومی در صورت نیاز
├── .htaccess                     # Rewrite و قواعد دسترسی
├── api/
│   └── index.php                 # API Front Controller
├── app/                          # Core و ماژول‌های PHP
│   └── bootstrap.php             # Bootstrap و Autoload
├── config/
│   ├── application.example.php
│   └── local.php                 # تنظیمات واقعی؛ خارج از Git و غیرقابل دسترسی HTTP
├── database/
│   └── migrations/
├── bin/                          # ابزارهای CLI؛ دسترسی HTTP مسدود
├── storage/
│   ├── logs/
│   ├── cache/
│   ├── backups/
│   ├── releases/
│   ├── update-backups/
│   └── temporary/
└── uploads/
    ├── images/
    ├── videos/
    └── fonts/
```

این ساختار یک طرح هدف است و نام مسیرها پیش از اولین Release با پیاده‌سازی واقعی هماهنگ می‌شود. تمام فایل‌های موردنیاز برنامه در `public_html` می‌مانند، اما `app/`, `config/`, `database/` و `storage/` از دسترسی مستقیم HTTP مسدود می‌شوند. دسترسی فایل‌سیستم با کمترین Permission لازم تنظیم می‌شود.

قواعد الزامی وب‌سرور:

- غیرفعال‌کردن Directory Listing.
- رد درخواست مستقیم به `app`, `config`, `database`, `storage`، فایل‌های پیکربندی، Dumpها، لاگ‌ها و فایل‌های موقت.
- جلوگیری از اجرای PHP، CGI و اسکریپت‌های دیگر در `uploads/`.
- پوشه‌های `uploads/` برای خواندن عمومی قابل دسترسی‌اند؛ نوشتن فقط برای کاربر PHP/مالک هاست مجاز است. مجوز پیشنهادی دایرکتوری `0755` و فایل `0644` است.
- فقط مسیرهای تعریف‌شده API به Front Controller هدایت شوند.
- مسیرهای واقعی فایل و خطاهای داخلی در پاسخ HTTP افشا نشوند.
- اگر میزبان `.htaccess` را نادیده بگیرد یا امکان اعمال قواعد معادل را ندهد، نصب تا رفع مشکل مجاز نیست.

## ۵. مرز مسئولیت Frontend و Backend

### Frontend

- نمایش صفحه خانه، گالری، منو و پنل.
- مدیریت وضعیت موقت UI، زبان، تم، فیلترها و مودال‌ها.
- دریافت داده از API و تبدیل پاسخ به مدل‌های TypeScript.
- ارسال فرم‌ها و فایل‌ها به API.
- نمایش خطاهای قابل‌فهم API.
- نگهداری تنظیمات ترجیحی غیرحساس مثل زبان یا تم کاربر در `localStorage` مجاز است؛ محتوای سایت، مجوز و اطلاعات مدیریتی در آن ذخیره نمی‌شود.

### Backend

- منبع حقیقت برای کاربران، مجوزها، تنظیمات، Draft، Published، Revision و Media.
- اعتبارسنجی مجدد تمام ورودی‌ها؛ اعتبارسنجی React جایگزین آن نیست.
- اجرای قواعد کسب‌وکار، انتشار اتمیک، Backup و Update.
- کنترل دسترسی هر درخواست مدیریتی.
- نگهداری Session، CSRF، محدودیت نرخ، ثبت رخداد و خطا.

هیچ Secret یا کلید مدیریتی در متغیرهای `VITE_*` قرار نمی‌گیرد؛ متغیرهای Vite در خروجی مرورگر قابل مشاهده‌اند.

## ۶. ماژول‌های Backend

هر ماژول مرز مشخص دارد و از طریق Serviceها و قراردادهای Application با دیگر ماژول‌ها ارتباط می‌گیرد. دسترسی مستقیم ماژول‌ها به جدول‌های یکدیگر محدود و مستند می‌شود.

| ماژول | مسئولیت |
|---|---|
| `Core` | Bootstrap، Router، Request/Response، DB، Error، Logger و Middleware |
| `Auth` | ورود، خروج، Session، تغییر رمز و احراز مجوز |
| `Dashboard` | خلاصه وضعیت و آمار مدیریتی |
| `Menu` | ساخت Snapshot و خواندن منوی عمومی |
| `Categories` | CRUD و مرتب‌سازی دسته‌بندی‌ها |
| `Products` | CRUD، قیمت، موجودی، تنوع و مرتب‌سازی محصولات |
| `Settings` | تنظیمات کافه، زبان و تنظیمات طراحی |
| `Media` | Upload، metadata، URL، حذف کنترل‌شده و وابستگی رسانه |
| `Publishing` | اعتبارسنجی، قفل و انتشار اتمیک Draft |
| `Revisions` | فهرست، مشاهده، Hash و بازیابی Revision به Draft؛ تاریخچه Append-only |
| `System` | نسخه نصب‌شده، سلامت و تنظیمات عملیاتی |
| `Updater` | دریافت، اعتبارسنجی و نصب Release و Rollback |
| `Backup` | ساخت، دانلود، اعتبارسنجی و Restore بک‌آپ کامل |
| `Audit` | ثبت عملیات حساس و رویدادهای مدیریتی |

الگوی داخلی پیشنهادی:

```text
ModuleName/
├── Domain/           # قواعد و مدل‌های دامنه
├── Application/      # Use Case و Service
├── Infrastructure/  # PDO Repository و سرویس‌های فایل
└── Http/             # Controller، Request validation و route handler
```

در ماژول‌های کوچک می‌توان فایل‌ها را ساده‌تر نگه داشت؛ هدف جداسازی مسئولیت است، نه ساختن پوشه‌های خالی و تشریفاتی.

## ۷. قرارداد API

پیشوند همه مسیرها `/api/v1` است. پاسخ موفق و خطا ساختار ثابت دارد. نمونه پیشنهادی:

```json
{
  "data": {},
  "meta": { "request_id": "..." },
  "error": null
}
```

در خطا `error` شامل `code`, `message` و در صورت امن بودن `details` است. کدهای HTTP استاندارد استفاده می‌شوند: `200/201/204`, `400`, `401`, `403`, `404`, `409`, `422`, `429`, `500`.

### API عمومی

| Method | Path | کاربرد |
|---|---|---|
| GET | `/menu` | آخرین Snapshot منتشرشده |
| GET | `/api/v1/health` | سلامت حداقلی و بدون افشای اطلاعات حساس |

`GET /menu` منبع اصلی سایت عمومی است و شامل تنظیمات، دسته‌بندی‌ها، محصولات و شناسه/زمان انتشار می‌شود. Endpoint عمومی نباید پارامتر یا مسیر جایگزین برای خواندن Draft داشته باشد.

### Auth و API مدیریتی

| Method | Path | کاربرد |
|---|---|---|
| GET | `/auth/csrf` | دریافت CSRF Token برای فرم ورود و عملیات بعدی |
| POST | `/auth/login` | ورود |
| POST | `/auth/logout` | خروج و نابودی Session |
| GET | `/auth/me` | وضعیت مدیر جاری |
| POST | `/auth/password` | تغییر رمز |
| GET/POST | `/admin/categories` | فهرست و ایجاد دسته‌بندی |
| PUT/DELETE | `/admin/categories/{id}` | ویرایش و حذف دسته‌بندی |
| POST | `/admin/categories/{id}/move` | جابه‌جایی ترتیب دسته‌بندی |
| GET/POST | `/admin/products` | فهرست و ایجاد محصول |
| PUT/DELETE | `/admin/products/{id}` | ویرایش و حذف محصول |
| POST | `/admin/products/{id}/move` | جابه‌جایی ترتیب محصول در دسته |
| POST | `/admin/products/bulk-price` | تغییر گروهی قیمت پایه |
| GET/PUT | `/admin/settings` | دریافت و ذخیره تنظیمات Draft |
| GET | `/admin/draft` | Snapshot پیش‌نویس برای پنل و Preview |
| POST | `/admin/draft/import` | جایگزینی اتمیک Draft از فایل JSON معتبر |
| POST | `/admin/publish` | انتشار Draft |
| GET | `/admin/revisions` | تاریخچه انتشار |
| GET | `/admin/revisions/{id}` | مشاهده Snapshot یک نسخه |
| POST | `/admin/revisions/{id}/restore` | کپی نسخه قدیمی به Draft |
| POST | `/admin/media` | آپلود رسانه با `multipart/form-data` و فیلدهای `kind` و `file` |
| GET | `/admin/media` | فهرست رسانه‌های فعال با فیلتر نوع |
| DELETE | `/admin/media/{id}` | حذف رسانه پس از بررسی وابستگی |
| GET | `/admin/system` | نسخه و وضعیت سیستم |
| POST | `/admin/system/update/check` | بررسی Release جدید |
| POST | `/admin/system/update/install` | شروع نصب Release تأییدشده |
| GET | `/admin/system/updates` | تاریخچه Update |
| POST | `/admin/backups` | ایجاد بک‌آپ |
| GET | `/admin/backups/{id}/download` | دانلود بک‌آپ |
| POST | `/admin/backups/restore` | Restore با تأیید صریح |

مسیرهای Auth، CRUD منو، Media و Publish/Revision در Sprintهای 2 تا 5 پیاده‌سازی شده‌اند. مسیرهای Update و Backup در Sprintهای بعدی اضافه می‌شوند. قرارداد دقیق Pagination، فیلترها و سیاست Idempotency در مراحل سخت‌سازی نهایی می‌شود.

## ۸. گردش Draft، Preview و Published

1. پنل پس از احراز هویت، Draft و `draft_version` سازگار را از API مدیریتی می‌خواند.
2. تغییر محصول، دسته‌بندی یا تنظیمات از طریق API ذخیره می‌شود و فقط Draft را تغییر می‌دهد.
3. Preview از Draft دریافت‌شده ساخته می‌شود و نباید به API عمومی متصل شود.
4. Publish در یک Transaction، قفل انتشار را می‌گیرد، `expected_draft_version` و `expected_revision_id` را بررسی می‌کند، Draft را اعتبارسنجی می‌کند، Snapshot کامل Draft را در Revision تغییرناپذیر ثبت و Snapshot عمومی فیلترشده را در `public_menu` جایگزین می‌کند.
5. در صورت شکست، Transaction Rollback می‌شود و نسخه عمومی قبلی بدون تغییر باقی می‌ماند.
6. سایت عمومی فقط `public_menu`/آخرین Snapshot را می‌خواند.
7. Restore یک Revision قدیمی، محتوای آن را در Draft کپی می‌کند. برای عمومی شدن باید Publish جداگانه انجام شود؛ Revision قدیمی حذف یا بازنویسی نمی‌شود.

برای جلوگیری از Race Condition، هر تغییر Draft نسخه `draft_version` را با Trigger دیتابیس افزایش می‌دهد. Publish/Restore ردیف `system_state` را قفل و نسخه مورد انتظار کلاینت را بررسی می‌کنند. Revision با Snapshot hash ثبت و به‌صورت Append-only محافظت می‌شود. Cache عمومی باید با شماره Revision یا ETag باطل شود.

## ۹. احراز هویت و امنیت

- Session سمت سرور؛ Cookie با `HttpOnly`, `Secure`, `SameSite=Lax` و Path محدود.
- چرخش Session ID پس از ورود و تغییر سطح دسترسی؛ Idle Timeout و Absolute Timeout.
- در محیط Production، Endpointهای Session بدون HTTPS درخواست را رد می‌کنند.
- رمز عبور با `password_hash()`، بررسی با `password_verify()` و ارتقای تدریجی Hash با `password_needs_rehash()`.
- CSRF Token برای تمام درخواست‌های تغییردهنده؛ SameSite به‌تنهایی کافی نیست.
- Rate Limit ورود با دو Bucket مستقل برای شناسه ورود و ترکیب شناسه ورود/IP، با قفل موقت کنترل‌شده.
- بررسی مجوز در هر Controller/Use Case؛ مخفی کردن دکمه در React کنترل دسترسی نیست.
- PDO Prepared Statements، محدودیت طول و نوع ورودی، جلوگیری از Mass Assignment.
- Escape خروجی و سیاست مجاز URL؛ رد `javascript:`, `data:` نامجاز و URLهای ناخواسته.
- اعتبارسنجی Upload با `finfo`، allowlist فرمت و پسوند، نام تصادفی، محدودیت حجم و رد فایل اجرایی.
- رسانه‌ها در `public_html/uploads/{images,videos,fonts}/YYYY/MM/` ذخیره می‌شوند؛ نام فایل روی دیسک UUID است و `.htaccess` اجرای اسکریپت و Directory Listing را می‌بندد.
- HTTPS، Security Headers، جلوگیری از Clickjacking، عدم افشای Stack Trace و Secret.
- HSTS فقط روی HTTPS، CSP محدود برای پاسخ‌های API، `Permissions-Policy` و Cross-Origin isolation headers.
- ثبت Audit برای Login، تغییر رمز، CRUD حساس، Publish، Restore، Update و Backup/Restore.
- کلید خصوصی Release خارج از هاست و خارج از Repository نگهداری می‌شود.

## ۱۰. سازگاری و توسعه آینده

- ماژول جدید باید API، مجوز، جداول/مهاجرت‌ها، تست و مستندات خود را داشته باشد.
- تغییر Schema فقط با Migration نسخه‌بندی‌شده انجام می‌شود.
- منطق Domain به Controller یا Component React منتقل نمی‌شود.
- برای عملیات طولانی Update/Backup، وضعیت مرحله‌ای و Lock پایدار در نظر گرفته می‌شود؛ درخواست طولانی مرورگر نباید تنها تضمین‌کننده اجرای عملیات باشد.
- سیستم فعلی رزرو، سفارش، پرداخت یا چندمدیریتی ندارد؛ افزودن این قابلیت‌ها پروژه مستقل طراحی دامنه خواهد بود.

## ۱۱. معیار پذیرش معماری

- هیچ مسیر Production برای خواندن Draft از API عمومی وجود ندارد.
- همه داده‌های عملیاتی سایت از PHP API و MariaDB می‌آیند.
- Backend در PHP 8.3+ و MariaDB 10.6+ یا MySQL 8.0.16+ اجرا می‌شود.
- تمام فایل‌های موردنیاز در `public_html` هستند، اما مسیرهای خصوصی از HTTP محافظت می‌شوند.
- رسانه‌ها در `uploads/` و metadata در دیتابیس‌اند.
- Publish و Restore محتوا از Update نرم‌افزار مستقل‌اند.
- UI فعلی و مسیرهای `/#/home`, `/#/menu`, `/#/admin`, `/#/preview` حفظ می‌شوند.
- هیچ سرویس Supabase برای Runtime لازم نیست.
