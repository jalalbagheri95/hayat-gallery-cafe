<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Application;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseCompatibility;
use Hayat\Core\Http\HttpException;
use Hayat\Modules\Backup\Application\BackupService;
use Hayat\Modules\Backup\Application\MaintenanceLock;
use Hayat\Modules\Updater\Infrastructure\ReleaseHttpClient;
use Hayat\Modules\Updater\Infrastructure\UpdateRepository;
use PDO;

final class UpdateService
{
    private readonly ReleaseHttpClient $http;
    private readonly ReleaseManifestVerifier $verifier;
    private readonly UpdateRepository $repository;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $connection,
        private readonly ?string $adminId,
    ) {
        $this->http = new ReleaseHttpClient($config);
        $this->verifier = new ReleaseManifestVerifier($config, $this->http);
        $this->repository = new UpdateRepository($connection);
    }

    /** @return array<string, mixed> */
    public function systemStatus(): array
    {
        $state = $this->repository->systemState();
        return [
            'application' => 'Hayat Gallery Cafe',
            'version' => $state['app_version'],
            'schema_version' => $state['schema_version'],
            'draft_version' => $state['draft_version'],
            'php_version' => PHP_VERSION,
            'database_engine' => $state['database_engine'],
            'database_version' => $state['database_version'],
            'release_channel' => 'stable',
            'update_installation_ready' => $this->installationReady(),
            'update_installation_note' => $this->installationReady()
                ? 'نصب نسخه پس از ایجاد بک‌آپ کامل و اعتبارسنجی بازیابی انجام می‌شود.'
                : 'کلید داخلی Backup، افزونه ZIP و دسترسی نوشتن به پوشه storage باید آماده باشند.',
        ];
    }

    /** @return array<string, mixed> */
    public function check(): array
    {
        $result = $this->checkInternal();
        unset($result['manifest'], $result['raw_manifest']);
        // The detached OpenSSL signature is binary data, not UTF-8 JSON text.
        // It is only needed internally for staging and must never be sent to the API client.
        unset($result['signature']);
        return $result;
    }

    /** @return array<string, mixed> */
    public function stage(): array
    {
        $check = $this->checkInternal();
        $updateId = (int) $check['update_id'];
        if (!$check['update_available']) {
            throw new HttpException(409, 'update_not_available', 'There is no newer release available to stage.');
        }
        if (!$check['compatible']) {
            throw new HttpException(409, 'update_not_compatible', 'The available release is not compatible with this server.');
        }

        $archive = $check['manifest']['update_archive'];
        $root = rtrim((string) $this->config->get('updater.release_root', ''), DIRECTORY_SEPARATOR);
        if ($root === '') {
            throw new HttpException(503, 'release_storage_unavailable', 'The release storage directory is not configured.');
        }
        $versionDirectory = $root . DIRECTORY_SEPARATOR . (string) $check['target_version'];
        $archivePath = $versionDirectory . DIRECTORY_SEPARATOR . (string) $archive['file'];
        $relativePath = (string) $check['target_version'] . '/' . (string) $archive['file'];
        $maxBytes = (int) $this->config->get('updater.max_archive_bytes', 104857600);

        try {
            if (is_file($archivePath)) {
                $existingHash = hash_file('sha256', $archivePath);
                if (!is_string($existingHash) || !hash_equals((string) $archive['sha256'], $existingHash)) {
                    @unlink($archivePath);
                }
            }
            if (!is_file($archivePath)) {
                $download = $this->http->download((string) $archive['url'], $archivePath, $maxBytes);
                if ($download['bytes'] !== (int) $archive['size'] || !hash_equals((string) $archive['sha256'], $download['sha256'])) {
                    @unlink($archivePath);
                    throw new HttpException(422, 'release_archive_checksum_mismatch', 'The downloaded update archive failed its size or SHA-256 check.');
                }
            }

            (new UpdateArchiveValidator($this->config))->validate($archivePath);
            $this->repository->markStaged($updateId, $relativePath, $archive);
        } catch (\Throwable $error) {
            $this->repository->markFailure(
                $updateId,
                $error instanceof HttpException ? $error->errorCode : 'stage_failed',
                $error->getMessage(),
            );
            if ($error instanceof HttpException) {
                throw $error;
            }
            throw new HttpException(500, 'update_stage_failed', 'The release could not be staged safely.');
        }

        return [
            'update_id' => $updateId,
            'version' => (string) $check['target_version'],
            'status' => 'staged',
            'archive_path' => $relativePath,
            'archive_sha256' => (string) $archive['sha256'],
            'archive_size' => (int) $archive['size'],
            'installation_ready' => $this->installationReady(),
            'installation_note' => $this->installationReady()
                ? 'بسته اعتبارسنجی شده و آماده نصب است؛ نصب قبل از تغییر فایل‌ها از وضعیت فعلی بک‌آپ می‌گیرد.'
                : 'برای نصب، کلید داخلی Backup، افزونه ZIP و دسترسی نوشتن به پوشه storage باید آماده باشند.',
        ];
    }

    public function install(int $updateId): array
    {
        if (!$this->installationReady()) {
            throw new HttpException(503, 'update_installation_unavailable', 'The server is not ready for a safe update. Verify the backup machine key, ZIP extension, and storage permissions.');
        }
        if ($updateId < 1) {
            throw new HttpException(422, 'invalid_update_id', 'A valid staged update ID is required.');
        }
        $update = $this->repository->findUpdate($updateId);
        if (!is_array($update) || $update['status'] !== 'staged') {
            throw new HttpException(409, 'update_not_staged', 'Only a fully verified staged update can be installed.');
        }
        $rawManifest = (string) $update['manifest_json'];
        $signature = (string) ($update['manifest_signature'] ?? '');
        if ($signature === '' || !hash_equals((string) $update['manifest_sha256'], hash('sha256', $rawManifest))) {
            throw new HttpException(409, 'staged_manifest_integrity_failed', 'The staged release manifest or signature is missing or has changed.');
        }
        $manifest = $this->verifier->verify($rawManifest, $signature);
        if ((string) $manifest['version'] !== (string) $update['target_version']) {
            throw new HttpException(409, 'staged_manifest_version_mismatch', 'The staged release version does not match its verified manifest.');
        }
        $this->assertCompatible($manifest);
        $archivePath = $this->stagedArchivePath($update, $manifest);
        (new UpdateArchiveValidator($this->config))->validate($archivePath);

        $maintenance = new MaintenanceLock($this->connection);
        $token = $maintenance->acquire('update');
        $backupService = new BackupService($this->config, $this->connection, $this->adminId);
        $backupId = null;
        $backupRecord = null;
        try {
            $backupId = $backupService->createInternalBackup('pre_update', $token);
            $backupRecord = $backupService->findRecord($backupId);
            $this->repository->markInstalling($updateId, $backupId);
            $installedFiles = (new UpdateArchiveInstaller($this->config, $this->connection))->install($archivePath, $manifest);
            $this->repository->markInstalled($updateId, $manifest, $backupId, $this->adminId);
            $maintenance->release($token);
            return [
                'update_id' => $updateId,
                'version' => (string) $manifest['version'],
                'status' => 'installed',
                'backup_id' => $backupId,
                'installed_file_count' => count($installedFiles),
            ];
        } catch (\Throwable $error) {
            if ($backupId !== null) {
                try {
                    if (!is_array($backupRecord)) throw new \RuntimeException('The pre-update backup record is unavailable.');
                    $backupService->restoreInternalBackup($backupRecord, $token);
                    $maintenance->clearAfterVerifiedRestore();
                    $this->repository->markFailure($updateId, 'update_install_failed', $error->getMessage());
                } catch (\Throwable $restoreError) {
                    throw new HttpException(503, 'update_recovery_failed', 'Update failed and automatic recovery could not be verified. The application remains in maintenance mode.');
                }
            } else {
                $maintenance->release($token);
            }
            if ($error instanceof HttpException) throw $error;
            throw new HttpException(500, 'update_install_failed', 'The release could not be installed. The previous files and database were restored.');
        }
    }

    /** Install a single administrator-uploaded ZIP containing release-manifest.json. */
    public function installManualUpload(array $upload): array
    {
        if (!$this->installationReady()) {
            throw new HttpException(503, 'update_installation_unavailable', 'The server is not ready for a safe update.');
        }
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        $temporaryPath = $upload['tmp_name'] ?? null;
        $size = (int) ($upload['size'] ?? 0);
        $maxBytes = (int) $this->config->get('updater.max_archive_bytes', 104857600);
        $actualSize = is_string($temporaryPath) && is_file($temporaryPath) ? filesize($temporaryPath) : false;
        if ($error !== UPLOAD_ERR_OK || !is_string($temporaryPath) || !is_uploaded_file($temporaryPath)
            || !is_int($actualSize) || $actualSize !== $size || $size < 1 || $size > $maxBytes
        ) {
            throw new HttpException(422, 'manual_update_upload_invalid', 'Upload one valid update ZIP within the configured size limit.');
        }

        $archive = new \ZipArchive();
        if ($archive->open($temporaryPath, \ZipArchive::CHECKCONS) !== true) {
            throw new HttpException(422, 'manual_update_archive_invalid', 'The uploaded update is not a valid ZIP archive.');
        }
        $rawManifest = $archive->getFromName('release-manifest.json');
        $archive->close();
        if (!is_string($rawManifest) || $rawManifest === '') {
            throw new HttpException(422, 'manual_update_manifest_missing', 'The ZIP must contain release-manifest.json at its root.');
        }
        $manifest = $this->verifier->verifyUnsigned($rawManifest);
        $this->assertCompatible($manifest);
        (new UpdateArchiveValidator($this->config))->validate($temporaryPath);

        $updateId = $this->repository->createManualUpdate($manifest, $rawManifest, $this->adminId);
        $maintenance = new MaintenanceLock($this->connection);
        $token = $maintenance->acquire('update');
        $backupService = new BackupService($this->config, $this->connection, $this->adminId);
        $backupId = null;
        $backupRecord = null;
        try {
            $backupId = $backupService->createInternalBackup('pre_update', $token);
            $backupRecord = $backupService->findRecord($backupId);
            $this->repository->markInstalling($updateId, $backupId);
            $installedFiles = (new UpdateArchiveInstaller($this->config, $this->connection))->install($temporaryPath, $manifest);
            $this->repository->markInstalled($updateId, $manifest, $backupId, $this->adminId);
            $maintenance->release($token);
            return ['update_id' => $updateId, 'version' => (string) $manifest['version'], 'status' => 'installed', 'backup_id' => $backupId, 'installed_file_count' => count($installedFiles), 'source' => 'manual'];
        } catch (\Throwable $failure) {
            if ($backupId !== null) {
                try {
                    if (!is_array($backupRecord)) throw new \RuntimeException('The pre-update backup record is unavailable.');
                    $backupService->restoreInternalBackup($backupRecord, $token);
                    $maintenance->clearAfterVerifiedRestore();
                    $this->repository->markFailure($updateId, 'manual_update_install_failed', $failure->getMessage());
                } catch (\Throwable) {
                    throw new HttpException(503, 'update_recovery_failed', 'Manual update failed and automatic recovery could not be verified. The application remains in maintenance mode.');
                }
            } else {
                $maintenance->release($token);
                $this->repository->markFailure($updateId, 'manual_update_install_failed', $failure->getMessage());
            }
            if ($failure instanceof HttpException) throw $failure;
            throw new HttpException(500, 'manual_update_install_failed', 'The manual update could not be installed; the previous state was restored.');
        }
    }

    public function rollback(int $releaseId): array
    {
        if (!$this->installationReady()) {
            throw new HttpException(503, 'rollback_unavailable', 'The server is not ready for a safe rollback. Verify the backup machine key, ZIP extension, and storage permissions.');
        }
        if ($releaseId < 1) {
            throw new HttpException(422, 'invalid_release_id', 'A valid release ID is required.');
        }
        $target = $this->repository->rollbackTarget($releaseId);
        if (!is_array($target) || (int) ($target['backup_id'] ?? 0) < 1) {
            throw new HttpException(409, 'rollback_backup_unavailable', 'No verified pre-update backup is available for the selected release.');
        }

        $maintenance = new MaintenanceLock($this->connection);
        $token = $maintenance->acquire('rollback');
        $backupService = new BackupService($this->config, $this->connection, $this->adminId);
        $safetyBackupId = null;
        $safetyBackupRecord = null;
        try {
            $targetBackupRecord = $backupService->findRecord((int) $target['backup_id']);
            $safetyBackupId = $backupService->createInternalBackup('pre_restore', $token);
            $safetyBackupRecord = $backupService->findRecord($safetyBackupId);
            $backupHistory = $backupService->recordsForRecovery();
            $systemHistory = $this->repository->captureSystemHistory();
            $backupService->restoreInternalBackup($targetBackupRecord, $token);
            $backupService->restoreRecordsForRecovery($backupHistory);
            $this->repository->restoreSystemHistory($systemHistory);
            $this->repository->recordRollback($target, $this->adminId, $safetyBackupId);
            $maintenance->clearAfterVerifiedRestore();
            return [
                'release_id' => $releaseId,
                'version' => (string) $target['version'],
                'status' => 'rolled_back',
                'safety_backup_id' => $safetyBackupId,
            ];
        } catch (\Throwable $error) {
            if ($safetyBackupId !== null) {
                try {
                    if (!is_array($safetyBackupRecord)) throw new \RuntimeException('The pre-rollback backup record is unavailable.');
                    $backupService->restoreInternalBackup($safetyBackupRecord, $token);
                    $maintenance->clearAfterVerifiedRestore();
                } catch (\Throwable) {
                    throw new HttpException(503, 'rollback_recovery_failed', 'Rollback failed and the pre-rollback state could not be restored. The application remains in maintenance mode.');
                }
            } else {
                $maintenance->release($token);
            }
            if ($error instanceof HttpException) throw $error;
            throw new HttpException(500, 'rollback_failed', 'The selected release could not be restored. The previous state was recovered.');
        }
    }

    /** @return list<array<string, mixed>> */
    public function updates(): array
    {
        return $this->repository->updateHistory();
    }

    /** @return list<array<string, mixed>> */
    public function releases(): array
    {
        return $this->repository->releaseHistory();
    }

    /** @return array<string, mixed> */
    private function checkInternal(): array
    {
        $manifestUrl = (string) $this->config->get('updater.manifest_url', '');
        if ($manifestUrl === '') {
            throw new HttpException(503, 'release_feed_not_configured', 'The release manifest URL is not configured.');
        }
        $rawManifest = $this->http->get($manifestUrl, 131072);
        $signature = $this->http->get($manifestUrl . '.sig', 2048);
        $manifest = $this->verifier->verify($rawManifest, $signature);
        $state = $this->repository->systemState();

        $reasons = [];
        if (version_compare(PHP_VERSION, (string) $manifest['min_php'], '<')) {
            $reasons[] = 'نسخه PHP هاست پایین‌تر از حداقل موردنیاز Release است.';
        }
        $reasons = array_merge($reasons, DatabaseCompatibility::reasons($state['database_engine'], $state['database_version'], $manifest));
        if ($state['schema_version'] < (int) $manifest['schema_min'] || $state['schema_version'] > (int) $manifest['schema_max']) {
            $reasons[] = 'نسخه Schema دیتابیس در بازه سازگار این Release نیست.';
        }
        if ($state['schema_version'] > (int) $manifest['schema_target']) {
            $reasons[] = 'Schema فعلی از Schema هدف این Release جدیدتر است.';
        }

        $available = version_compare((string) $manifest['version'], $state['app_version'], '>');
        $compatible = $reasons === [];
        $updateId = $this->repository->createCheck($manifest, $rawManifest, $signature, $compatible ? 'checked' : 'incompatible', $this->adminId);

        return [
            'update_id' => $updateId,
            'current_version' => $state['app_version'],
            'target_version' => (string) $manifest['version'],
            'current_schema' => $state['schema_version'],
            'target_schema' => (int) $manifest['schema_target'],
            'php_version' => PHP_VERSION,
            'min_php' => (string) $manifest['min_php'],
            'database_engine' => $state['database_engine'],
            'database_version' => $state['database_version'],
            'min_mariadb' => (string) $manifest['min_mariadb'],
            'min_mysql' => is_string($manifest['min_mysql'] ?? null) ? $manifest['min_mysql'] : null,
            'update_available' => $available,
            'compatible' => $compatible,
            'reasons' => $reasons,
            'commit' => (string) $manifest['commit'],
            'release_notes_url' => is_string($manifest['release_notes_url'] ?? null) ? $manifest['release_notes_url'] : null,
            'update_archive' => [
                'file' => (string) $manifest['update_archive']['file'],
                'size' => (int) $manifest['update_archive']['size'],
                'sha256' => (string) $manifest['update_archive']['sha256'],
            ],
            'manifest' => $manifest,
            'raw_manifest' => $rawManifest,
            'signature' => $signature,
        ];
    }

    private function assertCompatible(array $manifest): void
    {
        $state = $this->repository->systemState();
        if (version_compare(PHP_VERSION, (string) $manifest['min_php'], '<')
            || DatabaseCompatibility::reasons($state['database_engine'], $state['database_version'], $manifest) !== []
            || $state['schema_version'] < (int) $manifest['schema_min']
            || $state['schema_version'] > (int) $manifest['schema_max']
            || $state['schema_version'] > (int) $manifest['schema_target']
            || version_compare((string) $manifest['version'], $state['app_version'], '<=')
        ) {
            throw new HttpException(409, 'update_no_longer_compatible', 'The staged release is no longer compatible with the current application or database state.');
        }
    }

    private function installationReady(): bool
    {
        $key = $this->config->get('backup.machine_key');
        $decoded = is_string($key) ? base64_decode($key, true) : false;
        $backupRoot = (string) $this->config->get('backup.root', '');
        $temporaryRoot = (string) $this->config->get('backup.temporary_root', '');
        $storageWritable = $backupRoot !== '' && $temporaryRoot !== ''
            && is_dir(dirname($backupRoot)) && is_writable(dirname($backupRoot))
            && is_dir(dirname($temporaryRoot)) && is_writable(dirname($temporaryRoot));
        return is_string($decoded) && strlen($decoded) === 32 && class_exists(\ZipArchive::class) && $storageWritable;
    }

    private function stagedArchivePath(array $update, array $manifest): string
    {
        $root = realpath((string) $this->config->get('updater.release_root', ''));
        $relative = (string) ($update['archive_path'] ?? '');
        if (!is_string($root) || $relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\')
            || in_array('..', explode('/', $relative), true)
            || basename($relative) !== (string) $manifest['update_archive']['file']
        ) {
            throw new HttpException(409, 'staged_archive_path_invalid', 'The staged update archive path is invalid.');
        }
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $real = realpath($path);
        if (!is_string($real) || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real) || is_link($path)) {
            throw new HttpException(404, 'staged_archive_missing', 'The staged update archive is no longer available.');
        }
        $hash = hash_file('sha256', $real);
        $size = filesize($real);
        if (!is_string($hash) || !hash_equals((string) $update['archive_sha256'], $hash)
            || !hash_equals((string) $manifest['update_archive']['sha256'], $hash)
            || $size !== (int) $manifest['update_archive']['size']
        ) {
            throw new HttpException(409, 'staged_archive_integrity_failed', 'The staged update archive failed its SHA-256 or size check.');
        }
        return $real;
    }


}
