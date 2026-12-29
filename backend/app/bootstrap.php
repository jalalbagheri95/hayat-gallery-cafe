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

Hayat\Core\Logging\Logger::configure($config);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    Hayat\Core\Logging\Logger::warning($message, ['severity' => $severity, 'file' => $file, 'line' => $line]);
    return false;
});
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (is_array($error) && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        Hayat\Core\Logging\Logger::error('Fatal PHP error.', [
            'message' => preg_replace('/\\nStack trace:.*$/s', '', (string) ($error['message'] ?? 'Unknown fatal error')),
            'file' => (string) ($error['file'] ?? ''),
            'line' => (int) ($error['line'] ?? 0),
        ]);
    }
});

ini_set('display_errors', '0');
error_reporting(E_ALL);

return $config;
