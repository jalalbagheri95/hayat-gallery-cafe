<?php

declare(strict_types=1);

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Database\DatabasePlatform;
use Hayat\Core\Database\MigrationRunner;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;

$root = dirname(__DIR__);
$configDirectory = $root . '/config';
$storageDirectory = $root . '/storage';
$statePath = $storageDirectory . '/installer-state.php';
$lockPath = $storageDirectory . '/installer.lock';
$installedPath = $storageDirectory . '/installed.lock';

foreach ([$statePath, $lockPath, $installedPath, $configDirectory . '/local.php', $configDirectory . '/backup-key.php'] as $protectedPath) {
    if (is_link($protectedPath)) {
        http_response_code(500);
        exit('یک مسیر محافظت‌شده به‌صورت symbolic link تنظیم شده است. نصب برای حفظ امنیت متوقف شد.');
    }
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
if (!$isHttps) {
    http_response_code(400);
    exit('برای نصب، ابتدا HTTPS را در cPanel فعال کنید.');
}

if (is_file($installedPath)) {
    http_response_code(410);
    exit('این برنامه قبلاً نصب شده است. نصب‌کننده غیرفعال است.');
}

if ((is_file($configDirectory . '/local.php') || is_file($configDirectory . '/backup-key.php')) && !is_file($statePath)) {
    http_response_code(409);
    exit('فایل تنظیمات محلی از قبل وجود دارد اما نشانگر وضعیت نصب پیدا نشد. برای جلوگیری از بارگذاری یا بازنویسی تنظیمات، نصب متوقف شد.');
}

if (!is_dir($storageDirectory) || !is_writable($storageDirectory) || !is_dir($configDirectory) || !is_writable($configDirectory)) {
    http_response_code(500);
    exit('دسترسی نوشتن پوشه‌های config و storage برای PHP فراهم نیست. سطح دسترسی را در File Manager اصلاح کنید.');
}

require $root . '/app/bootstrap.php';

session_name('HAYAT_INSTALL_SESSID');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/install',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (!isset($_SESSION['installer_csrf']) || !is_string($_SESSION['installer_csrf'])) {
    $_SESSION['installer_csrf'] = bin2hex(random_bytes(32));
}

$requirements = [
    'PHP 8.3 یا جدیدتر' => PHP_VERSION_ID >= 80300,
    'PDO MySQL' => extension_loaded('pdo_mysql') && in_array('mysql', PDO::getAvailableDrivers(), true),
    'OpenSSL' => extension_loaded('openssl'),
    'Fileinfo' => extension_loaded('fileinfo'),
    'ZIP' => extension_loaded('zip'),
    'Mbstring' => extension_loaded('mbstring'),
    'پوشه config قابل نوشتن' => is_writable($configDirectory),
    'پوشه storage قابل نوشتن' => is_writable($storageDirectory),
    'پوشه uploads قابل نوشتن' => is_dir($root . '/uploads') && is_writable($root . '/uploads'),
];

$errorMessage = null;
$success = false;
$stateExists = is_file($statePath);
$localConfigExists = is_file($configDirectory . '/local.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string) $_SESSION['installer_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        $errorMessage = 'درخواست معتبر نیست. صفحه را تازه‌سازی و دوباره تلاش کنید.';
    } elseif (in_array(false, $requirements, true)) {
        http_response_code(500);
        $errorMessage = 'پیش‌نیازهای هاست کامل نیستند. موارد قرمز را برطرف کنید.';
    } else {
        $lockHandle = @fopen($lockPath, 'c');
        if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            $errorMessage = 'یک فرایند نصب دیگر در حال اجراست. چند لحظه بعد دوباره تلاش کنید.';
        } else {
            try {
                @chmod($lockPath, 0600);
                clearstatcache(true, $installedPath);
                if (is_file($installedPath)) {
                    throw new RuntimeException('این برنامه قبلاً نصب شده است.');
                }

                if (is_file($statePath)) {
                    $state = require $statePath;
                    if (!is_array($state) || !is_array($state['database'] ?? null)) {
                        throw new RuntimeException('وضعیت نصب ناقص یا نامعتبر است. فایل installer-state.php را بررسی کنید.');
                    }
                    $database = $state['database'];
                } else {
                    if (is_file($configDirectory . '/local.php') || is_file($configDirectory . '/backup-key.php')) {
                        throw new RuntimeException('فایل تنظیمات یا کلید قبلی وجود دارد. برای جلوگیری از بازنویسی اطلاعات، نصب متوقف شد.');
                    }
                    $database = [
                        'host' => trim((string) ($_POST['db_host'] ?? '')),
                        'port' => (int) ($_POST['db_port'] ?? 3306),
                        'name' => trim((string) ($_POST['db_name'] ?? '')),
                        'username' => trim((string) ($_POST['db_username'] ?? '')),
                        'password' => (string) ($_POST['db_password'] ?? ''),
                        'charset' => 'utf8mb4',
                    ];
                    if ($database['host'] === '' || $database['name'] === '' || $database['username'] === '' || $database['port'] < 1 || $database['port'] > 65535) {
                        throw new RuntimeException('اطلاعات اتصال دیتابیس کامل و معتبر نیست.');
                    }
                    $testConfig = new Config(['database' => $database]);
                    $connection = DatabaseConnection::connect($testConfig);
                    $platform = DatabasePlatform::detect($connection);
                    $minimumVersion = $platform->engine === 'mariadb' ? '10.6.0' : '8.0.16';
                    if (version_compare($platform->version, $minimumVersion, '<')) {
                        $engineLabel = $platform->engine === 'mariadb' ? 'MariaDB' : 'MySQL';
                        throw new RuntimeException(sprintf(
                            'نسخه %s هاست %s است؛ حداقل نسخه مورد نیاز %s است.',
                            $engineLabel,
                            $platform->version,
                            $minimumVersion,
                        ));
                    }

                    if ($platform->engine === 'mysql') {
                        try {
                            $binaryLogging = (int) $connection->query('SELECT @@GLOBAL.log_bin')->fetchColumn() === 1;
                            $trustFunctionCreators = (int) $connection->query('SELECT @@GLOBAL.log_bin_trust_function_creators')->fetchColumn() === 1;
                        } catch (Throwable $error) {
                            throw new RuntimeException(
                                'وضعیت Binary Logging در MySQL قابل بررسی نیست. از میزبان بخواهید دسترسی خواندن متغیرهای سراسری log_bin و log_bin_trust_function_creators را فراهم کند یا تنظیمات MySQL را بررسی کند.',
                                0,
                                $error,
                            );
                        }
                        if ($binaryLogging && !$trustFunctionCreators) {
                            throw new RuntimeException(
                                'در MySQL با Binary Logging فعال، برای ساخت Triggerهای برنامه باید متغیر سراسری log_bin_trust_function_creators=1 فعال باشد. از پشتیبانی هاست بخواهید این تنظیم را برای سرور فعال کند؛ نصب پیش از تغییر دیتابیس متوقف شد.',
                            );
                        }
                    }
                    $tableCount = (int) $connection->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
                    if ($tableCount !== 0) {
                        throw new RuntimeException('دیتابیس انتخاب‌شده خالی نیست. یک دیتابیس خالی مخصوص این سایت بسازید.');
                    }
                    $stateSource = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export(['database' => $database], true) . ";\n";
                    if (file_put_contents($statePath, $stateSource, LOCK_EX) !== strlen($stateSource) || !chmod($statePath, 0600)) {
                        @unlink($statePath);
                        throw new RuntimeException('ذخیره امن وضعیت نصب ممکن نشد. دسترسی پوشه storage را بررسی کنید.');
                    }
                }

                $connection = DatabaseConnection::connect(new Config(['database' => $database]));
                $machineKeyPath = $configDirectory . '/backup-key.php';
                if (!is_file($machineKeyPath)) {
                    $keySource = "<?php\n\ndeclare(strict_types=1);\n\nreturn ['key' => " . var_export(base64_encode(random_bytes(32)), true) . "];\n";
                    if (file_put_contents($machineKeyPath, $keySource, LOCK_EX) !== strlen($keySource) || !chmod($machineKeyPath, 0600)) {
                        @unlink($machineKeyPath);
                        throw new RuntimeException('ساخت کلید خصوصی Backup ناموفق بود.');
                    }
                }

                $migrationRunner = new MigrationRunner($connection, $root . '/database/migrations');
                $migrationRunner->migrate();

                $email = strtolower(trim((string) ($_POST['admin_email'] ?? '')));
                $displayName = trim((string) ($_POST['admin_name'] ?? ''));
                $password = (string) ($_POST['admin_password'] ?? '');
                $passwordConfirmation = (string) ($_POST['admin_password_confirmation'] ?? '');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                    throw new RuntimeException('ایمیل مدیر معتبر نیست.');
                }
                if ($displayName === '' || strlen($displayName) > 120) {
                    throw new RuntimeException('نام نمایشی مدیر را وارد کنید (حداکثر ۱۲۰ کاراکتر).');
                }
                if (strlen($password) < 12 || strlen($password) > 4096 || !hash_equals($password, $passwordConfirmation)) {
                    throw new RuntimeException('رمز باید حداقل ۱۲ کاراکتر باشد و تکرار آن دقیقاً مطابقت داشته باشد.');
                }
                $existingAdminCount = (int) $connection->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
                if ($existingAdminCount === 0) {
                    $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
                    $passwordHash = password_hash($password, $algorithm);
                    if (!is_string($passwordHash)) {
                        throw new RuntimeException('ساخت هش امن رمز عبور ناموفق بود.');
                    }
                    (new AdminUserRepository($connection))->create(Uuid::v4(), $email, $passwordHash, $displayName);
                } else {
                    $adminCheck = $connection->prepare('SELECT COUNT(*) FROM admin_users WHERE email = :email');
                    $adminCheck->execute(['email' => $email]);
                    if ($existingAdminCount !== 1 || (int) $adminCheck->fetchColumn() !== 1) {
                        throw new RuntimeException('در دیتابیس حساب مدیر دیگری وجود دارد. نصب اولیه متوقف شد.');
                    }
                    $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
                    $passwordHash = password_hash($password, $algorithm);
                    if (!is_string($passwordHash)) {
                        throw new RuntimeException('ساخت هش امن رمز عبور ناموفق بود.');
                    }
                    $adminIdQuery = $connection->prepare('SELECT id FROM admin_users WHERE email = :email LIMIT 1');
                    $adminIdQuery->execute(['email' => $email]);
                    $adminId = $adminIdQuery->fetchColumn();
                    if (!is_string($adminId)) {
                        throw new RuntimeException('حساب مدیر قبلی برای ادامه نصب پیدا نشد.');
                    }
                    (new AdminUserRepository($connection))->updatePassword($adminId, $passwordHash);
                }

                $localSource = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export(['database' => $database], true) . ";\n";
                $localTemp = $configDirectory . '/local.php.installing-' . bin2hex(random_bytes(6));
                if (file_put_contents($localTemp, $localSource, LOCK_EX) !== strlen($localSource) || !chmod($localTemp, 0600) || !rename($localTemp, $configDirectory . '/local.php')) {
                    @unlink($localTemp);
                    throw new RuntimeException('ذخیره فایل تنظیمات نهایی ناموفق بود.');
                }

                $installedSource = "Hayat Gallery Cafe installation completed\n" . gmdate('c') . "\n";
                if (file_put_contents($installedPath, $installedSource, LOCK_EX) !== strlen($installedSource) || !chmod($installedPath, 0600)) {
                    @unlink($installedPath);
                    throw new RuntimeException('قفل نهایی نصب ساخته نشد. نصب را دوباره اجرا نکنید و پوشه storage را بررسی کنید.');
                }
                @unlink($statePath);
                $success = true;
                $_SESSION['installer_csrf'] = bin2hex(random_bytes(32));
            } catch (Throwable $error) {
                $errorMessage = $error->getMessage();
            } finally {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }
}

$stateExists = is_file($statePath);
$localConfigExists = is_file($configDirectory . '/local.php');
$canStart = !$stateExists && !$localConfigExists;
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>نصب Hayat Gallery Café</title>
    <style>
        :root{color-scheme:light;font-family:Tahoma,Arial,sans-serif;background:#f4f3ef;color:#292823}*{box-sizing:border-box}body{margin:0;padding:32px 16px}.wrap{max-width:720px;margin:0 auto}.panel{background:#fff;border:1px solid #e6e3dc;border-radius:16px;padding:28px;box-shadow:0 12px 36px #2928230b}h1{font-size:23px;margin:0 0 8px}p{line-height:1.9;color:#68665e}.muted{font-size:13px}.section{margin-top:26px;padding-top:20px;border-top:1px solid #eeece7}h2{font-size:16px;margin:0 0 16px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}label{display:block;font-size:13px;font-weight:700;margin-bottom:7px}input{width:100%;padding:12px;border:1px solid #d8d5cd;border-radius:8px;font:inherit;direction:ltr;text-align:left}input:focus{outline:2px solid #b6a57d;outline-offset:1px}.field{margin-bottom:14px}.checks{list-style:none;padding:0;margin:0}.checks li{padding:9px 0;border-bottom:1px solid #f0eee9;font-size:13px}.ok{color:#28734d}.bad{color:#b33b32}.notice{padding:13px 15px;border-radius:9px;background:#f5f2e9;color:#62583e;line-height:1.8;margin:18px 0}.error{background:#fff0ee;color:#922f27}.success{background:#edf7f0;color:#205c39}.button{display:block;width:100%;border:0;border-radius:9px;padding:14px;background:#292823;color:white;font:inherit;font-weight:700;cursor:pointer;margin-top:22px}.button:disabled{opacity:.5;cursor:not-allowed}.foot{font-size:12px;text-align:center;margin-top:18px;color:#888}@media(max-width:560px){.grid{grid-template-columns:1fr}.panel{padding:20px}}
    </style>
</head>
<body>
<main class="wrap"><section class="panel">
    <h1>نصب Hayat Gallery Café</h1>
    <p class="muted">نصب‌کننده رسمی نسخه <?= htmlspecialchars((string) (require $root . '/config/application.example.php')['app']['version'], ENT_QUOTES, 'UTF-8') ?>. اطلاعات اتصال دیتابیس و حساب مدیر را وارد کنید؛ مراحل راه‌اندازی به‌صورت خودکار انجام می‌شود.</p>
    <?php if ($success): ?>
        <div class="notice success"><strong>نصب با موفقیت انجام شد.</strong><br>کلید Backup، ساختار دیتابیس و حساب مدیر ایجاد شدند. نصب‌کننده اکنون قفل است.</div>
        <a class="button" href="/#/admin" style="text-align:center;text-decoration:none">ورود به پنل مدیریت</a>
    <?php else: ?>
        <?php if ($errorMessage !== null): ?><div class="notice error"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <div class="section"><h2>۱. بررسی پیش‌نیازهای هاست</h2><ul class="checks">
            <?php foreach ($requirements as $name => $passed): ?><li class="<?= $passed ? 'ok' : 'bad' ?>"><?= $passed ? '✓' : '✕' ?> <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?>
        </ul></div>
        <?php if ($stateExists): ?>
            <div class="notice">یک نصب قبلی شروع شده اما کامل نشده است. برای ادامه، اطلاعات مدیر را وارد کنید. اتصال دیتابیس از وضعیت خصوصی ذخیره‌شده خوانده می‌شود.</div>
        <?php elseif (!$canStart): ?>
            <div class="notice error">فایل تنظیمات محلی وجود دارد اما نصب کامل نشده است. برای جلوگیری از بازنویسی اطلاعات، اجرای خودکار متوقف شده است. وضعیت را از طریق پشتیبانی بررسی کنید.</div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars((string) $_SESSION['installer_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <div class="section"><h2>۲. اطلاعات دیتابیس</h2>
                <div class="grid">
                    <div class="field"><label for="db_host">Database Host</label><input id="db_host" name="db_host" value="localhost" required <?= (!$canStart || $stateExists) ? 'disabled' : '' ?>></div>
                    <div class="field"><label for="db_port">Port</label><input id="db_port" name="db_port" type="number" min="1" max="65535" value="3306" required <?= (!$canStart || $stateExists) ? 'disabled' : '' ?>></div>
                    <div class="field"><label for="db_name">Database Name</label><input id="db_name" name="db_name" required <?= (!$canStart || $stateExists) ? 'disabled' : '' ?>></div>
                    <div class="field"><label for="db_username">Database Username</label><input id="db_username" name="db_username" required <?= (!$canStart || $stateExists) ? 'disabled' : '' ?>></div>
                </div>
                <div class="field"><label for="db_password">Database Password</label><input id="db_password" name="db_password" type="password" autocomplete="new-password" <?= (!$canStart || $stateExists) ? 'disabled' : '' ?>></div>
                <p class="muted">دیتابیس باید از قبل در cPanel ساخته شده و کاملاً خالی باشد. نام دیتابیس و کاربر معمولاً شامل پیشوند حساب cPanel است.</p>
            </div>
            <div class="section"><h2>۳. حساب مدیر اولیه</h2>
                <div class="field"><label for="admin_email">ایمیل مدیر</label><input id="admin_email" name="admin_email" type="email" maxlength="190" autocomplete="username" required></div>
                <div class="field"><label for="admin_name">نام نمایشی</label><input id="admin_name" name="admin_name" maxlength="120" required></div>
                <div class="grid">
                    <div class="field"><label for="admin_password">رمز عبور (حداقل ۱۲ کاراکتر)</label><input id="admin_password" name="admin_password" type="password" minlength="12" maxlength="4096" autocomplete="new-password" required></div>
                    <div class="field"><label for="admin_password_confirmation">تکرار رمز عبور</label><input id="admin_password_confirmation" name="admin_password_confirmation" type="password" minlength="12" maxlength="4096" autocomplete="new-password" required></div>
                </div>
            </div>
            <div class="notice">با شروع نصب، دیتابیس بررسی می‌شود و در صورت خالی بودن، جداول و حساب مدیر ساخته می‌شوند. رمزها در پاسخ صفحه یا لاگ برنامه نمایش داده نمی‌شوند.</div>
            <button class="button" type="submit" <?= (in_array(false, $requirements, true) || (!$canStart && !$stateExists)) ? 'disabled' : '' ?>>شروع نصب و راه‌اندازی</button>
        </form>
    <?php endif; ?>
</section><p class="foot">Hayat Gallery Café · Secure Web Installer</p></main>
</body>
</html>
