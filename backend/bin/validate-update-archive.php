<?php

declare(strict_types=1);

use Hayat\Modules\Updater\Application\UpdateArchiveValidator;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!isset($argv[1]) || !is_file($argv[1])) {
    fwrite(STDERR, "Usage: php bin/validate-update-archive.php /path/to/update.zip\n");
    exit(2);
}

/** @var Hayat\Core\Config\Config $config */
$config = require dirname(__DIR__) . '/app/bootstrap.php';

try {
    $result = (new UpdateArchiveValidator($config))->validate($argv[1]);
    fwrite(STDOUT, sprintf("Valid update archive: %d entries, %d uncompressed bytes.\n", $result['entries'], $result['uncompressed_bytes']));
} catch (Throwable $error) {
    fwrite(STDERR, 'Invalid update archive: ' . $error->getMessage() . "\n");
    exit(1);
}
