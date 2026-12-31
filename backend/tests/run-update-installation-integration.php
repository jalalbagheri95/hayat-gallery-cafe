<?php

declare(strict_types=1);

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Modules\Updater\Application\UpdateService;
use Hayat\Modules\Updater\Infrastructure\UpdateRepository;

$projectRoot = dirname(__DIR__, 2);
$baseConfig = require dirname(__DIR__) . '/app/bootstrap.php';
$databaseName = strtolower((string) $baseConfig->get('database.name', ''));
if (!str_contains($databaseName, 'test') || $baseConfig->get('app.environment') === 'production') {
    throw new RuntimeException('Update integration tests require a non-production database whose name contains "test".');
}

$connection = DatabaseConnection::connect($baseConfig);
$schemaVersion = (int) $connection->query('SELECT schema_version FROM system_state WHERE id = 1')->fetchColumn();
if ($schemaVersion < 8) throw new RuntimeException('Apply all migrations before running update integration tests.');
if ((int) $connection->query('SELECT COUNT(*) FROM backup_records')->fetchColumn() !== 0
    || (int) $connection->query('SELECT COUNT(*) FROM system_updates')->fetchColumn() !== 0
) {
    throw new RuntimeException('Update integration tests require empty backup_records and system_updates tables.');
}

$releaseVersion = getenv('GITHUB_REF_NAME') ?: ('v' . $baseConfig->get('app.version'));
$releaseVersion = ltrim($releaseVersion, 'v');
$installPackage = $projectRoot . '/release-output/hayat-gallery-cafe-install-v' . $releaseVersion . '.zip';
$updatePackage = $projectRoot . '/release-output/hayat-gallery-cafe-update-v' . $releaseVersion . '.zip';
if (!is_file($installPackage) || !is_file($updatePackage)) {
    throw new RuntimeException('Build install and update packages with npm run package:release before running update integration tests.');
}

$root = sys_get_temp_dir() . '/hayat-update-integration-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700, true)) throw new RuntimeException('Could not create the temporary update install root.');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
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
$versionParts = explode('.', $releaseVersion);
if (count($versionParts) !== 3 || !ctype_digit($versionParts[0]) || !ctype_digit($versionParts[1]) || !ctype_digit($versionParts[2])) {
    throw new RuntimeException('Update integration tests require a stable semantic version.');
}
$majorVersion = (int) $versionParts[0];
$minorVersion = (int) $versionParts[1];
$patchVersion = (int) $versionParts[2];
if ($patchVersion > 0) {
    $previousVersion = $majorVersion . '.' . $minorVersion . '.' . ($patchVersion - 1);
} elseif ($minorVersion > 0) {
    $previousVersion = $majorVersion . '.' . ($minorVersion - 1) . '.0';
} elseif ($majorVersion > 0) {
    $previousVersion = ($majorVersion - 1) . '.0.0';
} else {
    throw new RuntimeException('Update integration tests require a version greater than 0.0.0.');
}
$connection->prepare('UPDATE system_state SET app_version = :version WHERE id = 1')->execute(['version' => $previousVersion]);
$connection->prepare("UPDATE system_releases SET version = :version WHERE source = 'initial'")->execute(['version' => $previousVersion]);
$initialReleaseId = (int) $connection->query('SELECT id FROM system_releases ORDER BY id LIMIT 1')->fetchColumn();
$originalVersion = (string) $connection->query('SELECT app_version FROM system_state WHERE id = 1')->fetchColumn();
$createdUpdateIds = [];

try {
    $zip = new ZipArchive();
    if ($zip->open($installPackage, ZipArchive::CHECKCONS) !== true || !$zip->extractTo($root)) {
        throw new RuntimeException('Could not extract the install package into the update test fixture.');
    }
    $zip->close();

    $machineKey = $baseConfig->get('backup.machine_key');
    if (!is_string($machineKey) || strlen($machineKey) < 40) throw new RuntimeException('Create the server backup key before running update integration tests.');
    file_put_contents($root . '/config/local.php', "<?php\nreturn ['test_fixture_secret' => 'keep-this-local'];\n");
    file_put_contents($root . '/config/backup-key.php', "<?php\nreturn ['key' => " . var_export($machineKey, true) . "];\n");

    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($keyPair === false) throw new RuntimeException('Could not generate a temporary test signing key.');
    $privateKey = '';
    if (!openssl_pkey_export($keyPair, $privateKey)) throw new RuntimeException('Could not export the temporary test signing key.');
    $keyDetails = openssl_pkey_get_details($keyPair);
    if (!is_array($keyDetails) || !is_string($keyDetails['key'] ?? null)) throw new RuntimeException('Could not read the temporary test public key.');
    file_put_contents($root . '/config/release-public.pem', $keyDetails['key']);

    $storage = $root . '/storage';
    foreach (['backups', 'update-backups', 'temporary', 'releases'] as $directory) {
        if (!mkdir($storage . '/' . $directory, 0700, true) && !is_dir($storage . '/' . $directory)) {
            throw new RuntimeException('Could not create private update test storage.');
        }
    }

    $releaseDirectory = $storage . '/releases/' . $releaseVersion;
    if (!mkdir($releaseDirectory, 0700, true) && !is_dir($releaseDirectory)) throw new RuntimeException('Could not create the staged release directory.');
    $updateFileName = basename($updatePackage);
    $stagedArchive = $releaseDirectory . '/' . $updateFileName;
    if (!copy($updatePackage, $stagedArchive)) throw new RuntimeException('Could not stage the update archive for testing.');
    $updateHash = hash_file('sha256', $stagedArchive);
    $updateSize = filesize($stagedArchive);
    $installHash = hash_file('sha256', $installPackage);
    $installSize = filesize($installPackage);
    if (!is_string($updateHash) || !is_int($updateSize) || !is_string($installHash) || !is_int($installSize)) {
        throw new RuntimeException('Could not calculate test release archive metadata.');
    }

    $manifest = [
        'manifest_version' => 1,
        'product' => 'hayat-gallery-cafe',
        'version' => $releaseVersion,
        'commit' => str_repeat('a', 40),
        'built_at' => gmdate('c'),
        'min_php' => '8.3.0',
        'min_mariadb' => '10.6.0',
        'min_mysql' => '8.0.16',
        'schema_min' => 8,
        'schema_max' => 8,
        'schema_target' => 8,
        'update_archive' => [
            'file' => $updateFileName,
            'url' => 'https://github.com/example/hayat-gallery-cafe/releases/download/v' . $releaseVersion . '/' . $updateFileName,
            'sha256' => $updateHash,
            'size' => $updateSize,
        ],
        'install_archive' => [
            'file' => basename($installPackage),
            'url' => 'https://github.com/example/hayat-gallery-cafe/releases/download/v' . $releaseVersion . '/' . basename($installPackage),
            'sha256' => $installHash,
            'size' => $installSize,
        ],
    ];
    $rawManifest = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (!openssl_sign($rawManifest, $signature, $privateKey, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Could not sign the temporary test manifest.');

    $database = $baseConfig->get('database');
    $config = new Config([
        'app' => ['environment' => 'test', 'version' => $originalVersion, 'debug' => true],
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
        'updater' => [
            'release_root' => $storage . '/releases',
            'public_key_path' => $root . '/config/release-public.pem',
            'allowed_hosts' => ['github.com', 'objects.githubusercontent.com'],
            'max_archive_bytes' => 104857600,
            'max_archive_entries' => 5000,
            'max_archive_uncompressed_bytes' => 536870912,
        ],
    ]);

    $repository = new UpdateRepository($connection);
    $updateId = $repository->createCheck($manifest, $rawManifest, $signature, 'checked', null);
    $createdUpdateIds[] = $updateId;
    $relativePath = $releaseVersion . '/' . $updateFileName;
    $repository->markStaged($updateId, $relativePath, $manifest['update_archive']);
    $service = new UpdateService($config, $connection, null);

    $installed = $service->install($updateId);
    $assert($installed['status'] === 'installed' && $installed['version'] === $releaseVersion, 'A verified staged release should install successfully.');
    $assert((string) $connection->query('SELECT app_version FROM system_state WHERE id = 1')->fetchColumn() === $releaseVersion, 'Successful update should set the installed application version.');
    $releaseCount = $connection->prepare("SELECT COUNT(*) FROM system_releases WHERE version = :version AND source = 'update'");
    $releaseCount->execute(['version' => $releaseVersion]);
    $assert((int) $releaseCount->fetchColumn() === 1, 'Successful update should create a release history entry with its pre-update backup.');
    $assert((string) $connection->query('SELECT status FROM system_updates WHERE id = ' . $updateId)->fetchColumn() === 'installed', 'Successful update should finalize its update history record.');

    $initialRollback = $service->rollback($initialReleaseId);
    $assert($initialRollback['status'] === 'rolled_back' && $initialRollback['version'] === $originalVersion, 'Rollback should restore the previous release version.');
    $assert((string) $connection->query('SELECT app_version FROM system_state WHERE id = 1')->fetchColumn() === $originalVersion, 'Rollback should restore the previous application version.');
    $releaseCount->execute(['version' => $releaseVersion]);
    $assert((int) $releaseCount->fetchColumn() === 1, 'Rollback must preserve the release history of the version it replaced.');
    $assert((int) $connection->query("SELECT COUNT(*) FROM system_releases WHERE source = 'rollback'")->fetchColumn() === 1, 'Rollback should append a separate rollback history entry.');
    $assert((string) $connection->query('SELECT status FROM system_updates WHERE id = ' . $updateId)->fetchColumn() === 'rolled_back', 'Rollback should retain and update the original update history record.');

    $releaseHistory = $service->releases();
    $installedRelease = null;
    foreach ($releaseHistory as $release) {
        if ($release['version'] === $releaseVersion && $release['source'] === 'update') $installedRelease = $release;
    }
    $assert(is_array($installedRelease) && $installedRelease['rollback_available'] === true, 'Release history should retain a rollback path to the version installed before rollback.');
    $forwardRollback = $service->rollback((int) $installedRelease['id']);
    $assert($forwardRollback['status'] === 'rolled_back' && $forwardRollback['version'] === $releaseVersion, 'A retained safety snapshot should allow restoring the previously installed release.');
    $assert((string) $connection->query('SELECT app_version FROM system_state WHERE id = 1')->fetchColumn() === $releaseVersion, 'A second rollback should restore the selected historical version.');
    $assert((int) $connection->query("SELECT COUNT(*) FROM system_releases WHERE source = 'rollback'")->fetchColumn() === 2, 'Each rollback should append a separate release history entry.');
    $assert((int) $connection->query('SELECT COUNT(*) FROM backup_records WHERE status = \'ready\'')->fetchColumn() >= 2, 'Rollback should retain the internal snapshots needed for future recovery.');
} finally {
    try {
        $connection->exec('DELETE FROM system_releases WHERE id <> ' . $initialReleaseId);
        $connection->exec('DELETE FROM system_updates');
        $connection->exec('DELETE FROM backup_records');
        $connection->prepare('UPDATE system_state SET app_version = :version, maintenance_mode = 0, operation_token = NULL, operation_type = NULL, operation_started_at = NULL WHERE id = 1')
            ->execute(['version' => $originalVersion]);
    } catch (Throwable) {
        // The database is an isolated test database; preserve the original test failure.
    }
    $removeTree($root);
}

fwrite(STDOUT, sprintf("PASS: %d update installation and rollback integration assertions\n", $assertions));
