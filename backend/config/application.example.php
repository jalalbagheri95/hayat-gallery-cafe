<?php

declare(strict_types=1);

return [
    'app' => [
        'name' => 'Hayat Gallery Cafe',
        'version' => '1.2.3',
        'environment' => 'production',
        'debug' => false,
        'timezone' => 'UTC',
        'max_request_bytes' => 2097152,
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
];
