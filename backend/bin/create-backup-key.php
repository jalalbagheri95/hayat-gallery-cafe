<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$configDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config';
$keyPath = $configDirectory . DIRECTORY_SEPARATOR . 'backup-key.php';
if (is_file($keyPath) || is_link($keyPath)) {
    fwrite(STDERR, "A backup machine key already exists. It will not be overwritten.\n");
    exit(1);
}
if (!is_dir($configDirectory) || !is_writable($configDirectory)) {
    fwrite(STDERR, "The config directory is not writable.\n");
    exit(1);
}

$key = base64_encode(random_bytes(32));
$source = "<?php\n\ndeclare(strict_types=1);\n\nreturn ['key' => '" . $key . "'];\n";
$handle = @fopen($keyPath, 'xb');
if ($handle === false) {
    fwrite(STDERR, "Could not create the backup machine key file.\n");
    exit(1);
}

try {
    if (fwrite($handle, $source) !== strlen($source) || !fflush($handle)) {
        throw new RuntimeException('Could not write the backup machine key file.');
    }
} catch (Throwable $error) {
    fclose($handle);
    @unlink($keyPath);
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
fclose($handle);
if (!chmod($keyPath, 0600)) {
    @unlink($keyPath);
    fwrite(STDERR, "Could not set restrictive permissions on the backup machine key.\n");
    exit(1);
}

fwrite(STDOUT, "Backup machine key created with 0600 permissions. Keep config/backup-key.php private and include it in server-level backups outside this application.\n");
