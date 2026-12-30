<?php

declare(strict_types=1);

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Modules\Backup\Application\BackupService;
use Hayat\Modules\Backup\Infrastructure\BackupFileCollector;

$projectRoot = dirname(__DIR__, 2);
$baseConfig = require dirname(__DIR__) . '/app/bootstrap.php';
$databaseName = strtolower((string) $baseConfig->get('database.name', ''));
if (!str_contains($databaseName, 'test') || $baseConfig->get('app.environment') === 'production') {
    throw new RuntimeException('Backup integration tests require a non-production database whose name contains "test".');
}

$connection = DatabaseConnection::connect($baseConfig);
$schemaVersion = (int) $connection->query('SELECT schema_version FROM system_state WHERE id = 1')->fetchColumn();
if ($schemaVersion < 8) throw new RuntimeException('Apply all migrations before running backup integration tests.');
$existingBackups = (int) $connection->query('SELECT COUNT(*) FROM backup_records')->fetchColumn();
if ($existingBackups !== 0) throw new RuntimeException('Backup integration tests require an empty backup_records table.');

$releaseVersion = getenv('GITHUB_REF_NAME') ?: ('v' . $baseConfig->get('app.version'));
$releaseVersion = ltrim($releaseVersion, 'v');
$installPackage = $projectRoot . '/release-output/hayat-gallery-cafe-install-v' . $releaseVersion . '.zip';
if (!is_file($installPackage)) {
    throw new RuntimeException('Build the install package with npm run package:release before running backup integration tests.');
}

$root = sys_get_temp_dir() . '/hayat-backup-integration-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700, true)) throw new RuntimeException('Could not create the temporary install root.');
$backupIds = [];
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
};
$copyTree = static function (string $source, string $destination) use (&$copyTree): void {
    if (is_link($source)) throw new RuntimeException('The integration fixture must not contain symbolic links.');
    if (is_dir($source)) {
        if (!is_dir($destination) && !mkdir($destination, 0755, true) && !is_dir($destination)) {
            throw new RuntimeException('Could not create a test fixture directory.');
        }
        $items = scandir($source);
        if (!is_array($items)) throw new RuntimeException('Could not read a test fixture directory.');
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $copyTree($source . DIRECTORY_SEPARATOR . $item, $destination . DIRECTORY_SEPARATOR . $item);
        }
        return;
    }
    $parent = dirname($destination);
    if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
        throw new RuntimeException('Could not create a test fixture parent directory.');
    }
    if (!copy($source, $destination)) throw new RuntimeException('Could not copy a test fixture file.');
};
$removeTree = static function (string $directory) use (&$removeTree): void {
    if (!is_dir($directory) || is_link($directory)) return;
    $items = scandir($directory);
    if (!is_array($items)) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) $removeTree($path);
        else @unlink($path);
    }
    @rmdir($directory);
};

try {
    $zip = new ZipArchive();
    if ($zip->open($installPackage, ZipArchive::CHECKCONS) !== true || !$zip->extractTo($root)) {
        throw new RuntimeException('Could not extract the install package into the test fixture.');
    }
    $zip->close();

    $machineKey = $baseConfig->get('backup.machine_key');
    if (!is_string($machineKey) || strlen($machineKey) < 40) throw new RuntimeException('Create the server backup key before running backup integration tests.');
    $configDirectory = $root . '/config';
    file_put_contents($configDirectory . '/local.php', "<?php\nreturn ['test_fixture_secret' => 'keep-this-local'];\n");
    file_put_contents($configDirectory . '/backup-key.php', "<?php\nreturn ['key' => " . var_export($machineKey, true) . "];\n");
    $localConfigHash = hash_file('sha256', $configDirectory . '/local.php');
    $machineKeyFileHash = hash_file('sha256', $configDirectory . '/backup-key.php');

    // Host-level PHP overrides belong to the hosting environment, not the portable application backup.
    file_put_contents($root . '/.user.ini', "memory_limit=256M\n");
    file_put_contents($root . '/php.ini', "upload_max_filesize=8M\n");

    $storage = $root . '/storage';
    foreach (['backups', 'update-backups', 'temporary', 'cache', 'logs'] as $directory) {
        if (!mkdir($storage . '/' . $directory, 0700, true) && !is_dir($storage . '/' . $directory)) {
            throw new RuntimeException('Could not create private test storage.');
        }
    }
    $mediaUuid = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
    $mediaDirectory = $root . '/uploads/images/2026/12';
    if (!mkdir($mediaDirectory, 0755, true) && !is_dir($mediaDirectory)) throw new RuntimeException('Could not create the test media directory.');
    $mediaPath = $mediaDirectory . '/' . $mediaUuid . '.webp';
    file_put_contents($mediaPath, 'original-media-bytes');

    $collector = new BackupFileCollector();
    $collected = $collector->collect($root);
    $collectedPaths = array_column($collected, 'path');
    $assert(in_array('install/index.php', $collectedPaths, true), 'The full backup must preserve the installed web installer entry point.');
    $assert(in_array('install/.htaccess', $collectedPaths, true), 'The full backup must preserve installer access restrictions.');
    $assert(!in_array('config/local.php', $collectedPaths, true), 'The full backup must exclude the local configuration file.');
    $assert(!in_array('config/backup-key.php', $collectedPaths, true), 'The full backup must exclude the server machine key.');
    $assert(!in_array('.user.ini', $collectedPaths, true), 'The full backup must exclude host-level .user.ini overrides.');
    $assert(!in_array('php.ini', $collectedPaths, true), 'The full backup must exclude host-level php.ini overrides.');
    $assert(!array_filter($collectedPaths, static fn (string $path): bool => str_starts_with($path, 'storage/')), 'The full backup must not recursively include private backup storage.');

    $unknownFile = $root . '/unexpected-private-file.txt';
    file_put_contents($unknownFile, 'must-not-enter-backup');
    try {
        $collector->collect($root);
        $assert(false, 'Unknown files in the application root must be rejected by the backup allowlist.');
    } catch (RuntimeException) {
        $assert(true, 'Unknown files are rejected by the backup allowlist.');
    } finally {
        @unlink($unknownFile);
    }

    $symlinkPath = $root . '/assets/unsafe-link.js';
    if (symlink('/etc/passwd', $symlinkPath)) {
        try {
            $collector->collect($root);
            $assert(false, 'Symbolic links in the application tree must be rejected.');
        } catch (RuntimeException) {
            $assert(true, 'Symbolic links are rejected by the backup collector.');
        } finally {
            @unlink($symlinkPath);
        }
    }

    $database = $baseConfig->get('database');
    $config = new Config([
        'app' => ['environment' => 'test', 'version' => $baseConfig->get('app.version'), 'debug' => true],
        'database' => $database,
        'paths' => ['app_root' => $root],
        'backup' => [
            'root' => $storage . '/backups',
            'machine_root' => $storage . '/update-backups',
            'temporary_root' => $storage . '/temporary',
            'machine_key' => $machineKey,
            'max_archive_bytes' => 536870912,
            'max_uncompressed_bytes' => 1073741824,
            'max_entries' => 20000,
            'pbkdf2_iterations' => 100000,
        ],
    ]);
    $service = new BackupService($config, $connection, null);

    $connection->exec('DROP TABLE IF EXISTS backup_probe');
    $connection->exec('CREATE TABLE backup_probe (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, value VARCHAR(100) NOT NULL, binary_value BLOB NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $binaryProbe = "\xFF\xFE\x00\x80";
    $probeInsert = $connection->prepare('INSERT INTO backup_probe (value, binary_value) VALUES (:value, :binary_value)');
    $probeInsert->execute(['value' => 'before-backup', 'binary_value' => $binaryProbe]);
    $assetCandidates = glob($root . '/assets/*.js') ?: [];
    if ($assetCandidates === []) throw new RuntimeException('The install package contains no JavaScript asset to verify.');
    $assetPath = $assetCandidates[0];
    $originalAsset = file_get_contents($assetPath);
    $originalMedia = file_get_contents($mediaPath);
    if (!is_string($originalAsset) || !is_string($originalMedia)) throw new RuntimeException('Could not read the test fixture assets.');

    $passphrase = 'hayat-backup-integration-passphrase';
    $backup = $service->createManual($passphrase);
    $backupId = (int) $backup['id'];
    $backupIds[] = $backupId;
    $backupRecord = $service->findRecord($backupId);
    $assert($backupRecord['status'] === 'ready', 'A completed manual backup should be marked ready.');
    $manifest = json_decode((string) $backupRecord['manifest_json'], true, 128, JSON_THROW_ON_ERROR);
    $manifestPaths = array_column($manifest['files'] ?? [], 'path');
    $assert(!in_array('config/local.php', $manifestPaths, true), 'The encrypted backup manifest must not contain local.php.');
    $assert(!in_array('config/backup-key.php', $manifestPaths, true), 'The encrypted backup manifest must not contain backup-key.php.');
    $download = $service->downloadPath($backupId);
    $assert(is_file($download['path']) && (int) filesize($download['path']) === (int) $backupRecord['total_bytes'], 'A completed backup should be downloadable from private storage.');

    $connection->exec("INSERT INTO backup_probe (value) VALUES ('after-backup')");
    file_put_contents($assetPath, 'tampered-asset');
    file_put_contents($mediaPath, 'tampered-media');
    $restored = $service->restoreStored($backupId, $passphrase);
    $assert((int) $connection->query('SELECT COUNT(*) FROM backup_probe')->fetchColumn() === 1, 'Database restore should return to the backup snapshot.');
    $assert((string) $connection->query('SELECT value FROM backup_probe LIMIT 1')->fetchColumn() === 'before-backup', 'Database restore should recover the original row values.');
    $assert((string) $connection->query('SELECT binary_value FROM backup_probe LIMIT 1')->fetchColumn() === $binaryProbe, 'Database backup and restore should preserve binary values that are not valid UTF-8.');
    $assert(file_get_contents($assetPath) === $originalAsset, 'Database and file restore should restore application assets.');
    $assert(file_get_contents($mediaPath) === $originalMedia, 'Full backup restore should restore uploaded media.');
    $assert(hash_file('sha256', $configDirectory . '/local.php') === $localConfigHash, 'Restore should preserve the current host-local configuration.');
    $assert(hash_file('sha256', $configDirectory . '/backup-key.php') === $machineKeyFileHash, 'Restore should preserve the current host machine key.');
    $assert((int) $connection->query('SELECT maintenance_mode FROM system_state WHERE id = 1')->fetchColumn() === 0, 'Successful restore should release maintenance mode.');
    $assert($service->findRecord($backupId)['status'] === 'restored', 'A successfully restored backup should be marked restored.');
    $preRestoreId = (int) ($restored['pre_restore_backup_id'] ?? 0);
    $backupIds[] = $preRestoreId;
    $preRestoreRecord = $service->findRecord($preRestoreId);
    $assert($preRestoreRecord['backup_type'] === 'pre_restore' && $preRestoreRecord['status'] === 'ready', 'The automatic pre-restore snapshot should remain available after restore.');

    try {
        $service->restoreStored($backupId, 'deliberately-wrong-passphrase');
        $assert(false, 'Restore should reject an incorrect backup passphrase.');
    } catch (Throwable) {
        $assert(true, 'Incorrect passphrase is rejected.');
    }
    $assert((int) $connection->query('SELECT COUNT(*) FROM backup_probe')->fetchColumn() === 1, 'Failed restore should roll back to the pre-restore database.');
    $assert(file_get_contents($assetPath) === $originalAsset, 'Failed restore should roll back to the pre-restore application files.');
    $assert((int) $connection->query('SELECT maintenance_mode FROM system_state WHERE id = 1')->fetchColumn() === 0, 'Successful automatic rollback should release maintenance mode.');

    $uploadBackup = $service->createManual($passphrase);
    $uploadBackupId = (int) $uploadBackup['id'];
    $backupIds[] = $uploadBackupId;
    $uploadRecord = $service->findRecord($uploadBackupId);
    $uploadPath = $service->downloadPath($uploadBackupId)['path'];
    $connection->exec("INSERT INTO backup_probe (value) VALUES ('before-upload-restore')");
    file_put_contents($assetPath, 'second-tampered-asset');
    $uploadResult = $service->restoreUploaded([
        'error' => UPLOAD_ERR_OK,
        'tmp_name' => $uploadPath,
        'size' => (int) filesize($uploadPath),
        'name' => 'uploaded-backup.hpb',
    ], $passphrase);
    $assert((int) $connection->query('SELECT COUNT(*) FROM backup_probe')->fetchColumn() === 1, 'Uploaded backup restore should restore the database snapshot.');
    $assert(file_get_contents($assetPath) === $originalAsset, 'Uploaded backup restore should restore application files.');
    $assert((int) $connection->query('SELECT maintenance_mode FROM system_state WHERE id = 1')->fetchColumn() === 0, 'Uploaded backup restore should release maintenance mode.');
    $uploadedBackupId = (int) ($uploadResult['backup_id'] ?? 0);
    if ($uploadedBackupId > 0) $backupIds[] = $uploadedBackupId;
    $assert($uploadedBackupId > 0 && $service->findRecord($uploadedBackupId)['status'] === 'restored', 'An uploaded backup should be retained and recorded after successful restore.');
} finally {
    try {
        if ($connection->inTransaction()) $connection->rollBack();
        if ($connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'backup_records'")->fetchColumn()) {
            $connection->exec('DELETE FROM backup_records');
        }
        $connection->exec('DROP TABLE IF EXISTS backup_probe');
        if ($connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'system_state'")->fetchColumn()) {
            $connection->exec('UPDATE system_state SET maintenance_mode = 0, operation_token = NULL, operation_type = NULL, operation_started_at = NULL WHERE id = 1');
        }
    } catch (Throwable) {
        // The database is an isolated test database; preserve the original test failure.
    }
    $removeTree($root);
}

fwrite(STDOUT, sprintf("PASS: %d backup integration assertions\n", $assertions));
