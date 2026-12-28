<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Application;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;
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
        $databaseVersion = preg_match('/^\d+(?:\.\d+){1,2}/', $state['database_version'], $match) ? $match[0] : $state['database_version'];
        return [
            'application' => 'Hayat Gallery Cafe',
            'version' => $state['app_version'],
            'schema_version' => $state['schema_version'],
            'draft_version' => $state['draft_version'],
            'php_version' => PHP_VERSION,
            'database_version' => $databaseVersion,
            'release_channel' => 'stable',
            'update_installation_ready' => false,
            'update_installation_note' => 'نصب و بازگشت نسخه پس از اتصال Backup کامل در Sprint 9 فعال می‌شود.',
        ];
    }

    /** @return array<string, mixed> */
    public function check(): array
    {
        $result = $this->checkInternal();
        unset($result['manifest'], $result['raw_manifest']);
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
            'installation_ready' => false,
            'installation_note' => 'بسته دریافت و اعتبارسنجی شد. نصب پس از فعال شدن Backup کامل در Sprint 9 ممکن می‌شود.',
        ];
    }

    public function install(int $updateId): never
    {
        if ($updateId < 1) {
            throw new HttpException(422, 'invalid_update_id', 'A valid staged update ID is required.');
        }
        throw new HttpException(503, 'update_backup_provider_unavailable', 'Installing a release is disabled until full pre-update file and database backup/restore is available.');
    }

    public function rollback(int $releaseId): never
    {
        if ($releaseId < 1) {
            throw new HttpException(422, 'invalid_release_id', 'A valid release ID is required.');
        }
        throw new HttpException(503, 'update_backup_provider_unavailable', 'Release rollback is disabled until full backup/restore is available.');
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

        $databaseVersion = preg_match('/^\d+(?:\.\d+){1,2}/', $state['database_version'], $match) ? $match[0] : '0.0.0';
        $reasons = [];
        if (version_compare(PHP_VERSION, (string) $manifest['min_php'], '<')) {
            $reasons[] = 'نسخه PHP هاست پایین‌تر از حداقل موردنیاز Release است.';
        }
        if (version_compare($databaseVersion, (string) $manifest['min_mariadb'], '<')) {
            $reasons[] = 'نسخه MariaDB هاست پایین‌تر از حداقل موردنیاز Release است.';
        }
        if ($state['schema_version'] < (int) $manifest['schema_min'] || $state['schema_version'] > (int) $manifest['schema_max']) {
            $reasons[] = 'نسخه Schema دیتابیس در بازه سازگار این Release نیست.';
        }
        if ($state['schema_version'] > (int) $manifest['schema_target']) {
            $reasons[] = 'Schema فعلی از Schema هدف این Release جدیدتر است.';
        }

        $available = version_compare((string) $manifest['version'], $state['app_version'], '>');
        $compatible = $reasons === [];
        $updateId = $this->repository->createCheck($manifest, $rawManifest, $compatible ? 'checked' : 'incompatible', $this->adminId);

        return [
            'update_id' => $updateId,
            'current_version' => $state['app_version'],
            'target_version' => (string) $manifest['version'],
            'current_schema' => $state['schema_version'],
            'target_schema' => (int) $manifest['schema_target'],
            'php_version' => PHP_VERSION,
            'min_php' => (string) $manifest['min_php'],
            'database_version' => $databaseVersion,
            'min_mariadb' => (string) $manifest['min_mariadb'],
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
        ];
    }


}
