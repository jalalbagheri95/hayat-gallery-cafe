<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Application;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabasePlatform;
use Hayat\Core\Http\HttpException;
use Hayat\Modules\Backup\Infrastructure\BackupArchiveBuilder;
use Hayat\Modules\Backup\Infrastructure\BackupDatabaseExporter;
use Hayat\Modules\Backup\Infrastructure\BackupDatabaseImporter;
use Hayat\Modules\Backup\Infrastructure\BackupRepository;
use PDO;
use RuntimeException;
use ZipArchive;

final class BackupService
{
    private readonly BackupRepository $repository;
    private readonly MaintenanceLock $maintenance;
    private readonly BackupCrypto $crypto;
    private readonly BackupArchiveValidator $validator;
    private readonly BackupDatabaseExporter $databaseExporter;
    private readonly BackupDatabaseImporter $databaseImporter;
    private readonly BackupArchiveBuilder $archiveBuilder;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $connection,
        private readonly ?string $adminId,
    ) {
        $this->repository = new BackupRepository($connection);
        $this->maintenance = new MaintenanceLock($connection);
        $this->crypto = new BackupCrypto($config);
        $this->validator = new BackupArchiveValidator($config);
        $this->databaseExporter = new BackupDatabaseExporter();
        $this->databaseImporter = new BackupDatabaseImporter();
        $this->archiveBuilder = new BackupArchiveBuilder(new \Hayat\Modules\Backup\Infrastructure\BackupFileCollector());
    }

    public function createManual(string $passphrase): array
    {
        $token = $this->maintenance->acquire('backup');
        try {
            return $this->createLockedBackup($passphrase, 'passphrase', 'manual');
        } finally {
            $this->maintenance->release($token);
        }
    }

    public function createInternalBackup(string $purpose, ?string $lockToken = null): int
    {
        if (!in_array($purpose, ['pre_update', 'pre_restore', 'rollback'], true)) {
            throw new \InvalidArgumentException('Unsupported internal backup purpose.');
        }
        $ownedToken = $lockToken === null;
        $token = $lockToken ?? $this->maintenance->acquire($purpose === 'pre_update' ? 'update' : 'backup');
        try {
            if (!$ownedToken) $this->maintenance->assertOwned($token);
            $key = $this->config->get('backup.machine_key');
            if (!is_string($key) || strlen($key) < 32) {
                throw new HttpException(503, 'backup_machine_key_missing', 'The server backup key is not initialized. Run php bin/create-backup-key.php first.');
            }
            $record = $this->createLockedBackup($key, 'machine', $purpose);
            return (int) $record['id'];
        } finally {
            if ($ownedToken) $this->maintenance->release($token);
        }
    }

    public function list(): array
    {
        return $this->repository->list();
    }

    public function findRecord(int $id): array
    {
        $record = $this->repository->find($id);
        if (!is_array($record)) throw new HttpException(404, 'backup_not_found', 'The requested backup record was not found.');
        return $record;
    }

    public function retainInternalBackup(array $record): int
    {
        if (($record['encryption_mode'] ?? null) !== 'machine'
            || !in_array($record['backup_type'] ?? null, ['pre_update', 'pre_restore', 'rollback'], true)
        ) {
            throw new RuntimeException('Only an internal machine backup can be retained after a database restore.');
        }
        return $this->repository->recreateReady($record);
    }

    /** @return list<array<string, mixed>> */
    public function recordsForRecovery(): array
    {
        return $this->repository->allForRecovery();
    }

    /** @param list<array<string, mixed>> $records */
    public function restoreRecordsForRecovery(array $records): void
    {
        $this->repository->restoreHistory($records);
    }

    public function downloadPath(int $id): array
    {
        $record = $this->repository->find($id);
        if (!is_array($record) || !in_array($record['status'], ['ready', 'restored'], true) || $record['backup_type'] !== 'manual' || $record['encryption_mode'] !== 'passphrase') {
            throw new HttpException(404, 'backup_not_found', 'The requested downloadable backup was not found.');
        }
        $path = $this->absoluteBackupPath((string) $record['relative_path']);
        $hash = hash_file('sha256', $path);
        if (!is_string($hash) || !hash_equals((string) $record['archive_sha256'], $hash)) {
            throw new HttpException(409, 'backup_integrity_failed', 'The stored backup failed its integrity check.');
        }
        return ['path' => $path, 'file_name' => (string) $record['file_name'], 'size' => (int) $record['total_bytes']];
    }

    public function restoreStored(int $id, string $passphrase, bool $preserveConfig = true): array
    {
        $record = $this->repository->find($id);
        if (!is_array($record) || !in_array($record['status'], ['ready', 'restored'], true) || $record['backup_type'] !== 'manual' || $record['encryption_mode'] !== 'passphrase') {
            throw new HttpException(404, 'backup_not_found', 'The requested backup was not found or cannot be restored.');
        }
        $source = $this->absoluteBackupPath((string) $record['relative_path']);
        $storedHash = hash_file('sha256', $source);
        if (!is_string($storedHash) || !hash_equals((string) $record['archive_sha256'], $storedHash)) {
            throw new HttpException(409, 'backup_integrity_failed', 'The stored backup failed its integrity check.');
        }
        $token = $this->maintenance->acquire('restore');
        $temporary = $this->createTemporaryDirectory('restore-' . $record['backup_uuid']);
        $preRestoreId = null;
        $preRestoreRecord = null;
        try {
            $this->repository->markRestoring($id);
            $preRestoreId = $this->createInternalBackup('pre_restore', $token);
            $preRestoreRecord = $this->repository->find($preRestoreId);
            if (!is_array($preRestoreRecord)) throw new RuntimeException('The pre-restore backup record could not be loaded.');
            $zipPath = $temporary . DIRECTORY_SEPARATOR . 'restore.zip';
            $this->crypto->decryptFile($source, $zipPath, $passphrase);
            $manifest = $this->restoreZip($zipPath, $temporary . DIRECTORY_SEPARATOR . 'extracted', $preserveConfig);
            if ($this->tableExists('backup_records')) {
                $this->repository->markReady($id, (string) $record['archive_sha256'], (int) $record['total_bytes'], (string) $record['manifest_json'], (int) $record['file_count'], (int) $record['table_count']);
                $this->repository->markRestoring($id);
                $this->repository->markRestored($id);
                $preRestoreId = $this->repository->recreateReady($preRestoreRecord);
            }
            $this->maintenance->clearAfterVerifiedRestore();
            return ['restored_backup_id' => $id, 'pre_restore_backup_id' => $preRestoreId, 'manifest' => $manifest];
        } catch (\Throwable $error) {
            if ($preRestoreId !== null) {
                try {
                    $this->restoreInternalBackup($preRestoreRecord, $token);
                    $this->maintenance->clearAfterVerifiedRestore();
                } catch (\Throwable) {
                    // Keep maintenance mode enabled if recovery itself fails.
                }
            }
            if ($this->tableExists('backup_records')) $this->repository->markFailed($id, 'backup_restore_failed', $error->getMessage());
            throw $error;
        } finally {
            $this->removeDirectory($temporary);
            try {
                if ($preRestoreId === null || !$this->maintenance->isActive()) $this->maintenance->release($token);
            } catch (\Throwable) {
                // The database restore may have replaced the operation token; a verified restore clears it directly.
            }
        }
    }

    public function restoreUploaded(array $upload, string $passphrase, bool $preserveConfig = true): array
    {
        $this->assertUpload($upload);
        $token = $this->maintenance->acquire('restore');
        $temporary = $this->createTemporaryDirectory('restore-upload-' . bin2hex(random_bytes(6)));
        $preRestoreId = null;
        $preRestoreRecord = null;
        $storedPath = null;
        $completed = false;
        try {
            $uploadedPath = $temporary . DIRECTORY_SEPARATOR . 'uploaded.hpb';
            if (!move_uploaded_file((string) $upload['tmp_name'], $uploadedPath) && !copy((string) $upload['tmp_name'], $uploadedPath)) {
                throw new HttpException(400, 'backup_upload_failed', 'The uploaded backup could not be staged.');
            }
            chmod($uploadedPath, 0600);
            $preRestoreId = $this->createInternalBackup('pre_restore', $token);
            $preRestoreRecord = $this->repository->find($preRestoreId);
            if (!is_array($preRestoreRecord)) throw new RuntimeException('The pre-restore backup record could not be loaded.');
            $zipPath = $temporary . DIRECTORY_SEPARATOR . 'restore.zip';
            $this->crypto->decryptFile($uploadedPath, $zipPath, $passphrase);
            $manifest = $this->restoreZip($zipPath, $temporary . DIRECTORY_SEPARATOR . 'extracted', $preserveConfig);
            if ($this->tableExists('backup_records')) $preRestoreId = $this->repository->recreateReady($preRestoreRecord);

            $backupRoot = $this->config->requireString('backup.root');
            $this->ensurePrivateDirectory($backupRoot);
            $fileName = 'hayat-backup-restored-' . gmdate('Ymd-His') . '-' . $manifest['backup_uuid'] . '.hpb';
            $storedPath = $backupRoot . DIRECTORY_SEPARATOR . $fileName;
            if (!copy($uploadedPath, $storedPath) || !chmod($storedPath, 0600)) {
                throw new RuntimeException('The restored backup file could not be retained in private storage.');
            }
            $storedSize = filesize($storedPath);
            $storedHash = hash_file('sha256', $storedPath);
            if (!is_int($storedSize) || !is_string($storedHash)) {
                throw new RuntimeException('The restored backup file failed its final integrity check.');
            }
            $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $existing = $this->repository->findByUuid((string) $manifest['backup_uuid']);
            if (is_array($existing)) {
                if ($existing['backup_type'] !== 'manual' || $existing['encryption_mode'] !== 'passphrase') {
                    throw new RuntimeException('The uploaded backup UUID conflicts with a non-downloadable internal backup.');
                }
                $restoredBackupId = (int) $existing['id'];
                $this->repository->updateStorage(
                    $restoredBackupId,
                    $fileName,
                    $this->relativeToRoot($this->config->requireString('paths.app_root'), $storedPath),
                    $storedHash,
                    $storedSize,
                    $manifestJson,
                    (int) $manifest['file_count'],
                    (int) $manifest['table_count'],
                );
            } else {
                $restoredBackupId = $this->repository->create([
                    'backup_uuid' => (string) $manifest['backup_uuid'],
                    'file_name' => $fileName,
                    'relative_path' => $this->relativeToRoot($this->config->requireString('paths.app_root'), $storedPath),
                    'backup_type' => 'manual',
                    'encryption_mode' => 'passphrase',
                    'app_version' => (string) $manifest['app_version'],
                    'schema_version' => (int) $manifest['schema_version'],
                    'archive_sha256' => $storedHash,
                    'file_count' => (int) $manifest['file_count'],
                    'table_count' => (int) $manifest['table_count'],
                    'total_bytes' => $storedSize,
                    'manifest_json' => $manifestJson,
                    'created_by' => $this->adminId,
                ]);
                $this->repository->markReady($restoredBackupId, $storedHash, $storedSize, $manifestJson, (int) $manifest['file_count'], (int) $manifest['table_count']);
            }
            $this->repository->markRestored($restoredBackupId);
            $this->maintenance->clearAfterVerifiedRestore();
            $completed = true;
            return ['backup_id' => $restoredBackupId, 'pre_restore_backup_id' => $preRestoreId, 'manifest' => $manifest];
        } catch (\Throwable $error) {
            if ($preRestoreId !== null) {
                try {
                    $this->restoreInternalBackup($preRestoreRecord, $token);
                    $this->maintenance->clearAfterVerifiedRestore();
                } catch (\Throwable) {
                    // Keep maintenance mode enabled if recovery itself fails.
                }
            }
            throw $error;
        } finally {
            if (!$completed && is_string($storedPath)) @unlink($storedPath);
            $this->removeDirectory($temporary);
            try {
                if ($preRestoreId === null || !$this->maintenance->isActive()) $this->maintenance->release($token);
            } catch (\Throwable) {
                // A successful restore may have replaced the operation token.
            }
        }
    }

    public function restoreInternalBackup(array|int $record, string $lockToken): array
    {
        if (is_int($record)) {
            $loaded = $this->repository->find($record);
            if (!is_array($loaded)) throw new RuntimeException('The internal recovery backup record could not be loaded.');
            $record = $loaded;
        }
        $id = (int) ($record['id'] ?? 0);
        if ($id < 1 || ($record['status'] ?? null) !== 'ready' || ($record['encryption_mode'] ?? null) !== 'machine'
            || !in_array($record['backup_type'], ['pre_update', 'pre_restore', 'rollback'], true)
        ) {
            throw new RuntimeException('The internal recovery backup is unavailable.');
        }
        $key = $this->config->get('backup.machine_key');
        if (!is_string($key) || strlen($key) < 32) throw new RuntimeException('The server backup key is unavailable.');
        $source = $this->absoluteBackupPath((string) $record['relative_path']);
        if (!hash_equals((string) $record['archive_sha256'], (string) hash_file('sha256', $source))) {
            throw new RuntimeException('The internal recovery backup failed its checksum.');
        }
        $temporary = $this->createTemporaryDirectory('internal-restore-' . $record['backup_uuid']);
        try {
            $zipPath = $temporary . DIRECTORY_SEPARATOR . 'restore.zip';
            $this->crypto->decryptFile($source, $zipPath, $key);
            $manifest = $this->restoreZip($zipPath, $temporary . DIRECTORY_SEPARATOR . 'extracted', true);
            if ($this->tableExists('backup_records')) {
                $this->repository->markReady($id, (string) $record['archive_sha256'], (int) $record['total_bytes'], (string) $record['manifest_json'], (int) $record['file_count'], (int) $record['table_count']);
            }
            return ['backup_id' => $id, 'manifest' => $manifest, 'lock_token' => $lockToken];
        } finally {
            $this->removeDirectory($temporary);
        }
    }

    private function createLockedBackup(string $passphrase, string $encryptionMode, string $backupType): array
    {
        $appRoot = $this->config->requireString('paths.app_root');
        $rootKey = $encryptionMode === 'machine' ? 'backup.machine_root' : 'backup.root';
        $storageRoot = $this->config->requireString($rootKey);
        $temporaryRoot = $this->config->requireString('backup.temporary_root');
        $this->ensurePrivateDirectory($storageRoot);
        $this->ensurePrivateDirectory($temporaryRoot);
        $uuid = $this->uuid();
        $fileName = 'hayat-backup-' . gmdate('Ymd-His') . '-' . $uuid . '.hpb';
        $targetPath = rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
        $relativePath = $this->relativeToRoot($appRoot, $targetPath);
        $state = $this->connection->query('SELECT app_version, schema_version FROM system_state WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($state)) throw new RuntimeException('System version metadata is unavailable for backup.');

        $recordId = $this->repository->create([
            'backup_uuid' => $uuid,
            'file_name' => $fileName,
            'relative_path' => $relativePath,
            'backup_type' => $backupType,
            'encryption_mode' => $encryptionMode,
            'app_version' => (string) $state['app_version'],
            'schema_version' => (int) $state['schema_version'],
            'archive_sha256' => str_repeat('0', 64),
            'file_count' => 0,
            'table_count' => 0,
            'total_bytes' => 0,
            'manifest_json' => null,
            'created_by' => $this->adminId,
        ]);
        $temporary = $this->createTemporaryDirectory('backup-' . $uuid);
        try {
            $databaseDirectory = $temporary . DIRECTORY_SEPARATOR . 'database';
            $databaseStats = $this->databaseExporter->export($this->connection, $databaseDirectory);
            $zipPath = $temporary . DIRECTORY_SEPARATOR . 'payload.zip';
            $built = $this->archiveBuilder->build(
                $appRoot,
                $databaseDirectory,
                $zipPath,
                $uuid,
                (string) $state['app_version'],
                (int) $state['schema_version'],
                $databaseStats,
                (int) $this->config->get('backup.max_entries', 20000),
                (int) $this->config->get('backup.max_uncompressed_bytes', 1073741824),
            );
            $encrypted = $this->crypto->encryptFile($zipPath, $targetPath, $passphrase);
            $manifestJson = json_encode($built['manifest'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $this->repository->markReady($recordId, $encrypted['sha256'], $encrypted['bytes'], $manifestJson);
            $this->connection->prepare('UPDATE backup_records SET file_count = :files, table_count = :tables WHERE id = :id')
                ->execute(['files' => $built['file_count'], 'tables' => $built['table_count'], 'id' => $recordId]);
            return ['id' => $recordId, 'backup_uuid' => $uuid, 'file_name' => $fileName, 'file_size' => $encrypted['bytes'], 'sha256' => $encrypted['sha256'], 'file_count' => $built['file_count'], 'table_count' => $built['table_count'], 'created_at' => gmdate('c')];
        } catch (\Throwable $error) {
            @unlink($targetPath);
            $this->repository->markFailed($recordId, 'backup_creation_failed', $error->getMessage());
            throw $error;
        } finally {
            $this->removeDirectory($temporary);
        }
    }

    private function restoreZip(string $zipPath, string $extractionDirectory, bool $preserveConfig): array
    {
        $manifest = $this->validator->validate($zipPath);
        $currentDatabase = DatabasePlatform::detect($this->connection);
        $sourceDatabase = $manifest['database'] ?? null;
        if (!is_array($sourceDatabase)) {
            if ($currentDatabase->engine !== 'mariadb') {
                throw new HttpException(409, 'backup_database_engine_unknown', 'This legacy backup does not identify its database engine and cannot be safely restored to MySQL.');
            }
        } elseif (($sourceDatabase['engine'] ?? null) !== $currentDatabase->engine) {
            throw new HttpException(409, 'backup_database_engine_mismatch', sprintf(
                'This backup was created on %s and cannot be restored to %s. Restore it to the same database engine.',
                (string) ($sourceDatabase['engine'] ?? 'an unknown database engine'),
                $currentDatabase->engine,
            ));
        }
        if (!mkdir($extractionDirectory, 0700, true) && !is_dir($extractionDirectory)) {
            throw new RuntimeException('Could not create the backup extraction directory.');
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true || !$zip->extractTo($extractionDirectory)) {
            throw new RuntimeException('The validated backup archive could not be extracted.');
        }
        $zip->close();

        $appRoot = $this->config->requireString('paths.app_root');
        $databaseSchemaPath = $extractionDirectory . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.json';
        $databaseSchemaRaw = @file_get_contents($databaseSchemaPath);
        if (!is_string($databaseSchemaRaw)) throw new RuntimeException('The backup database schema metadata is missing.');
        try {
            $databaseSchema = json_decode($databaseSchemaRaw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('The backup database schema metadata is invalid.');
        }
        if (!is_array($databaseSchema)) throw new RuntimeException('The backup database schema metadata is invalid.');
        $schemaDatabase = $databaseSchema['database'] ?? null;
        if (is_array($sourceDatabase)) {
            if (!is_array($schemaDatabase)
                || ($schemaDatabase['engine'] ?? null) !== $sourceDatabase['engine']
                || ($schemaDatabase['version'] ?? null) !== $sourceDatabase['version']
            ) {
                throw new HttpException(409, 'backup_database_metadata_mismatch', 'The backup database engine metadata does not match its archive manifest.');
            }
        } elseif (is_array($schemaDatabase)) {
            if (($schemaDatabase['engine'] ?? null) !== $currentDatabase->engine) {
                throw new HttpException(409, 'backup_database_engine_mismatch', 'The backup database engine does not match the current server.');
            }
        } elseif ($currentDatabase->engine !== 'mariadb') {
            throw new HttpException(409, 'backup_database_engine_unknown', 'This legacy backup does not identify its database engine and cannot be safely restored to MySQL.');
        }

        foreach ($manifest['files'] as $file) {
            $relative = (string) $file['path'];
            if ($preserveConfig && in_array($relative, ['config/local.php', 'config/backup-key.php'], true) && is_file($appRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative))) {
                continue;
            }
            $source = $extractionDirectory . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $destination = $appRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $this->replaceFile($source, $destination, (int) $file['mode'], $relative);
        }

        $databaseDirectory = $extractionDirectory . DIRECTORY_SEPARATOR . 'database';
        $this->databaseImporter->restore($this->connection, $databaseDirectory);
        return $manifest;
    }

    private function replaceFile(string $source, string $destination, int $mode, string $relative): void
    {
        if (!is_file($source) || is_link($source)) throw new RuntimeException('A validated backup file is missing during restore.');
        $appRoot = realpath($this->config->requireString('paths.app_root'));
        if (!is_string($appRoot) || $relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\')
            || str_contains($relative, ':') || in_array('..', explode('/', $relative), true)
        ) {
            throw new RuntimeException('A backup restore path is invalid.');
        }
        $segments = explode('/', $relative);
        array_pop($segments);
        $directory = $appRoot;
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') throw new RuntimeException('A backup restore path contains an invalid segment.');
            $directory .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($directory) || (file_exists($directory) && !is_dir($directory))) {
                throw new RuntimeException('A backup restore directory is a symbolic link or a non-directory file.');
            }
            if (!is_dir($directory) && !mkdir($directory, 0750) && !is_dir($directory)) {
                throw new RuntimeException('Could not create a directory during backup restore.');
            }
            $realDirectory = realpath($directory);
            if (!is_string($realDirectory) || !str_starts_with($realDirectory, $appRoot . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('A backup restore directory resolved outside the application root.');
            }
        }
        if (is_link($destination) || (file_exists($destination) && !is_file($destination))) {
            throw new RuntimeException('A backup restore target is a symbolic link or a non-file.');
        }
        $temporary = $destination . '.restore-' . bin2hex(random_bytes(6));
        if (!copy($source, $temporary)) throw new RuntimeException('A backup file could not be staged for restore.');
        $safeMode = $mode & 0755;
        if (str_starts_with($relative, 'config/')) $safeMode = 0640;
        if (!chmod($temporary, $safeMode) || !rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('A backup file could not be atomically restored.');
        }
    }

    private function absoluteBackupPath(string $relativePath): string
    {
        $root = realpath($this->config->requireString('paths.app_root'));
        if (!is_string($root) || $relativePath === '' || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) {
            throw new RuntimeException('The backup path is invalid.');
        }
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $real = realpath($path);
        if (!is_string($real) || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real) || is_link($path)) {
            throw new RuntimeException('The backup file is not available in private storage.');
        }
        return $real;
    }

    private function relativeToRoot(string $root, string $path): string
    {
        $rootReal = realpath($root);
        $parent = realpath(dirname($path));
        if (!is_string($rootReal) || !is_string($parent) || !str_starts_with($parent, $rootReal . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('The backup storage directory must be inside the application root.');
        }
        return str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($rootReal) + 1));
    }

    private function createTemporaryDirectory(string $prefix): string
    {
        $root = $this->config->requireString('backup.temporary_root');
        $this->ensurePrivateDirectory($root);
        $path = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . preg_replace('/[^A-Za-z0-9_-]/', '-', $prefix) . '-' . bin2hex(random_bytes(5));
        if (!mkdir($path, 0700, true)) throw new RuntimeException('Could not create a private backup staging directory.');
        return $path;
    }

    private function ensurePrivateDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) throw new RuntimeException('A private backup directory could not be created.');
        if (is_link($path)) throw new RuntimeException('Backup storage directories must not be symbolic links.');
        chmod($path, 0700);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path) || is_link($path)) return;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) @rmdir($entry->getPathname());
            else @unlink($entry->getPathname());
        }
        @rmdir($path);
    }

    private function assertUpload(array $upload): void
    {
        $maxBytes = (int) $this->config->get('backup.max_archive_bytes', 536870912);
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
            || !is_file($upload['tmp_name']) || is_link($upload['tmp_name'])
            || !is_int($upload['size'] ?? null) || $upload['size'] < 1 || $upload['size'] > $maxBytes
            || strtolower(pathinfo((string) ($upload['name'] ?? ''), PATHINFO_EXTENSION)) !== 'hpb'
        ) {
            throw new HttpException(422, 'backup_upload_invalid', 'Upload a valid .hpb backup file within the configured size limit.');
        }
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    private function tableExists(string $table): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) return false;
        $statement = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
        $statement->execute(['table' => $table]);
        return (int) $statement->fetchColumn() > 0;
    }
}
