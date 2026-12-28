<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80300) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Hayat Gallery Cafe requires PHP 8.3 or newer.';
    exit;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Hayat\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$config = Hayat\Core\Config\Config::load(dirname(__DIR__) . '/config');
date_default_timezone_set((string) $config->get('app.timezone', 'UTC'));

if ((bool) $config->get('app.debug', false)) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
}

return $config;
