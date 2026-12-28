<?php

declare(strict_types=1);

use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Database\MigrationRunner;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** @var Hayat\Core\Config\Config $config */
$config = require dirname(__DIR__) . '/app/bootstrap.php';

try {
    $connection = DatabaseConnection::connect($config);
    $runner = new MigrationRunner($connection, dirname(__DIR__) . '/database/migrations');
    $applied = $runner->migrate();

    if ($applied === []) {
        fwrite(STDOUT, "Database schema is already up to date.\n");
    } else {
        foreach ($applied as $migration) {
            fwrite(STDOUT, "Applied: {$migration}\n");
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Migration failed: ' . $error->getMessage() . "\n");
    exit(1);
}
