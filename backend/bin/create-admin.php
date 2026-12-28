<?php

declare(strict_types=1);

use Hayat\Core\Database\DatabaseConnection;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** @var Hayat\Core\Config\Config $config */
$config = require dirname(__DIR__) . '/app/bootstrap.php';

$readLine = static function (string $prompt): string {
    fwrite(STDOUT, $prompt);
    return trim((string) fgets(STDIN));
};

$readPassword = static function (): string {
    fwrite(STDOUT, 'Password (minimum 12 characters): ');
    $canHide = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec') && trim((string) shell_exec('stty -g 2>/dev/null')) !== '';
    if ($canHide) {
        shell_exec('stty -echo');
    } else {
        fwrite(STDOUT, "\nWarning: terminal echo could not be disabled.\n");
    }
    try {
        $password = rtrim((string) fgets(STDIN), "\r\n");
    } finally {
        if ($canHide) {
            shell_exec('stty echo');
            fwrite(STDOUT, "\n");
        }
    }

    return $password;
};

try {
    $email = strtolower($readLine('Administrator email: '));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        throw new RuntimeException('A valid email address is required.');
    }
    $displayName = $readLine('Display name (optional): ');
    $password = $readPassword();
    if (strlen($password) < 12 || strlen($password) > 4096) {
        throw new RuntimeException('Password must contain at least 12 characters.');
    }

    $connection = DatabaseConnection::connect($config);
    $idBytes = random_bytes(16);
    $idBytes[6] = chr((ord($idBytes[6]) & 0x0f) | 0x40);
    $idBytes[8] = chr((ord($idBytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($idBytes);
    $id = sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    $hash = password_hash($password, $algorithm);
    if (!is_string($hash)) {
        throw new RuntimeException('Password hashing failed.');
    }

    (new AdminUserRepository($connection))->create($id, $email, $hash, $displayName);
    fwrite(STDOUT, "Administrator account created. Store the credentials securely.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Administrator setup failed: ' . $error->getMessage() . "\n");
    exit(1);
}
