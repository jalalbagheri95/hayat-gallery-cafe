<?php

declare(strict_types=1);

return [
    'app' => [
        'name' => 'Hayat Gallery Cafe',
        'version' => '1.2.5',
        'environment' => 'production',
        'debug' => false,
        'timezone' => 'UTC',
        'max_request_bytes' => 2097152,
        'max_upload_request_bytes' => 536870912,
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'cpanel_database_name',
        'username' => 'cpanel_database_user',
        'password' => 'replace-with-a-long-random-password',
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
        'upload_root' => __DIR__ . '/../uploads',
        'public_base_url' => '/uploads',
    ],
    'paths' => [
        'app_root' => dirname(__DIR__),
    ],
    'logging' => [
        'directory' => __DIR__ . '/../storage/logs',
        'max_file_bytes' => 5242880,
    ],
    'updater' => [
        'manifest_url' => 'https://github.com/jalalbagheri95/hayat-gallery-cafe/releases/latest/download/hayat-gallery-cafe.manifest.json',
        'public_key_path' => __DIR__ . '/release-public.pem',
        'release_root' => __DIR__ . '/../storage/releases',
        'max_archive_bytes' => 104857600,
        'max_archive_uncompressed_bytes' => 536870912,
        'max_archive_entries' => 5000,
        'allowed_hosts' => ['github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'],
    ],
    'backup' => [
        'root' => __DIR__ . '/../storage/backups',
        'machine_root' => __DIR__ . '/../storage/update-backups',
        'temporary_root' => __DIR__ . '/../storage/temporary',
        'machine_key_path' => __DIR__ . '/backup-key.php',
        'max_archive_bytes' => 536870912,
        'max_uncompressed_bytes' => 1073741824,
        'max_entries' => 20000,
        'pbkdf2_iterations' => 600000,
    ],
];
