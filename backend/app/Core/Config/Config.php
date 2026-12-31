<?php

declare(strict_types=1);

namespace Hayat\Core\Config;

final class Config
{
    /** @param array<string, mixed> $values */
    public function __construct(private readonly array $values)
    {
    }

    public static function load(string $configDirectory): self
    {
        $values = [
            'app' => [
                'name' => 'Hayat Gallery Cafe',
                'version' => '1.2.9',
                'environment' => self::environment('APP_ENV', 'production'),
                'debug' => self::environment('APP_DEBUG', 'false') === 'true',
                'timezone' => 'UTC',
                'max_request_bytes' => 2 * 1024 * 1024,
                'max_upload_request_bytes' => 512 * 1024 * 1024,
            ],
            'database' => [
                'host' => self::environment('DB_HOST', '127.0.0.1'),
                'port' => (int) self::environment('DB_PORT', '3306'),
                'name' => self::environment('DB_DATABASE', ''),
                'username' => self::environment('DB_USERNAME', ''),
                'password' => self::environment('DB_PASSWORD', ''),
                'charset' => 'utf8mb4',
            ],
            'session' => [
                'name' => 'HAYATSESSID',
                'idle_timeout' => 1800,
                'absolute_timeout' => 43200,
            ],
            'security' => [
                'login_max_attempts' => 5,
                'login_window_seconds' => 900,
                'login_block_seconds' => 900,
            ],
            'media' => [
                'upload_root' => rtrim(dirname($configDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads',
                'public_base_url' => '/uploads',
            ],
            'paths' => [
                'app_root' => rtrim(dirname($configDirectory), DIRECTORY_SEPARATOR),
            ],
            'logging' => [
                'directory' => rtrim(dirname($configDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs',
                'max_file_bytes' => 5242880,
            ],
            'updater' => [
                'manifest_url' => 'https://github.com/jalalbagheri95/hayat-gallery-cafe/releases/latest/download/hayat-gallery-cafe.manifest.json',
                'public_key_path' => rtrim($configDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'release-public.pem',
                'release_root' => rtrim(dirname($configDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'releases',
                'max_archive_bytes' => 104857600,
                'max_archive_uncompressed_bytes' => 536870912,
                'max_archive_entries' => 5000,
                'allowed_hosts' => ['github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'],
            ],
            'backup' => [
                'root' => rtrim(dirname($configDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups',
                'machine_root' => rtrim(dirname($configDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'update-backups',
                'temporary_root' => rtrim(dirname($configDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'temporary',
                'machine_key_path' => rtrim($configDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'backup-key.php',
                'max_archive_bytes' => 536870912,
                'max_uncompressed_bytes' => 1073741824,
                'max_entries' => 20000,
                'pbkdf2_iterations' => 600000,
            ],
        ];

        $localFile = rtrim($configDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'local.php';
        if (is_file($localFile)) {
            $local = require $localFile;
            if (!is_array($local)) {
                throw new \RuntimeException('The local configuration file must return an array.');
            }
            $values = array_replace_recursive($values, $local);
        }

        $backupKeyFile = rtrim($configDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'backup-key.php';
        if (is_file($backupKeyFile)) {
            $backupKey = require $backupKeyFile;
            if (!is_array($backupKey) || !is_string($backupKey['key'] ?? null)) {
                throw new \RuntimeException('The backup key file is invalid.');
            }
            $values['backup']['machine_key'] = $backupKey['key'];
        }

        return new self($values);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    public function requireString(string $key): string
    {
        $value = $this->get($key);
        if (!is_string($value) || trim($value) === '') {
            throw new \RuntimeException(sprintf('Required configuration value "%s" is missing.', $key));
        }

        return $value;
    }

    private static function environment(string $key, string $default): string
    {
        $value = getenv($key);
        return $value === false ? $default : $value;
    }
}
