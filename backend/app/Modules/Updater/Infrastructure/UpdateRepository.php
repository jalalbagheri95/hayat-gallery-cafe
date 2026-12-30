<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Infrastructure;

use Hayat\Core\Database\DatabasePlatform;
use PDO;

final class UpdateRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /** @return array{app_version: string, schema_version: int, draft_version: int, database_engine: string, database_version: string, database_server_version: string, database_version_comment: string} */
    public function systemState(): array
    {
        $row = $this->connection->query('SELECT app_version, schema_version, draft_version FROM system_state WHERE id = 1')->fetch();
        if (!is_array($row)) {
            throw new \RuntimeException('System state is not initialized.');
        }
        $database = DatabasePlatform::detect($this->connection);
        return [
            'app_version' => (string) $row['app_version'],
            'schema_version' => (int) $row['schema_version'],
            'draft_version' => (int) $row['draft_version'],
            'database_engine' => $database->engine,
            'database_version' => $database->version,
            'database_server_version' => $database->serverVersion,
            'database_version_comment' => $database->versionComment,
        ];
    }

    /** @param array<string, mixed> $manifest */
    public function createCheck(array $manifest, string $rawManifest, string $signature, string $status, ?string $adminId): int
    {
        $state = $this->systemState();
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO system_updates (
    from_version, target_version, commit_sha, status, stage,
    manifest_sha256, manifest_json, manifest_signature, started_by, created_at, updated_at
) VALUES (
    :from_version, :target_version, :commit_sha, :status, 'manifest_verified',
    :manifest_sha256, :manifest_json, :manifest_signature, :started_by, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
)
SQL);
        $statement->execute([
            'from_version' => $state['app_version'],
            'target_version' => (string) $manifest['version'],
            'commit_sha' => (string) $manifest['commit'],
            'status' => $status,
            'manifest_sha256' => hash('sha256', $rawManifest),
            'manifest_json' => $rawManifest,
            'manifest_signature' => $signature,
            'started_by' => $adminId,
        ]);
        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, mixed> $manifest */
    public function createManualUpdate(array $manifest, string $rawManifest, ?string $adminId): int
    {
        $state = $this->systemState();
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO system_updates (
    from_version, target_version, commit_sha, status, stage,
    manifest_sha256, manifest_json, manifest_signature, started_by, created_at, updated_at
) VALUES (
    :from_version, :target_version, :commit_sha, 'staged', 'manual_manifest_verified',
    :manifest_sha256, :manifest_json, NULL, :started_by, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
)
SQL);
        $statement->execute([
            'from_version' => $state['app_version'],
            'target_version' => (string) $manifest['version'],
            'commit_sha' => (string) $manifest['commit'],
            'manifest_sha256' => hash('sha256', $rawManifest),
            'manifest_json' => $rawManifest,
            'started_by' => $adminId,
        ]);
        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, mixed> $archive */
    public function markStaged(int $id, string $relativePath, array $archive): void
    {
        $statement = $this->connection->prepare(<<<'SQL'
UPDATE system_updates
SET status = 'staged', stage = 'archive_verified', archive_path = :archive_path,
    archive_sha256 = :archive_sha256, updated_at = UTC_TIMESTAMP(6), error_code = NULL, error_message = NULL
WHERE id = :id AND status IN ('checked', 'staged')
SQL);
        $statement->execute([
            'archive_path' => $relativePath,
            'archive_sha256' => (string) $archive['sha256'],
            'id' => $id,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('The update record could not be marked as staged.');
        }
    }

    public function markFailure(int $id, string $code, string $message): void
    {
        $statement = $this->connection->prepare(<<<'SQL'
UPDATE system_updates
SET status = 'failed', stage = 'failed', error_code = :error_code,
    error_message = :error_message, updated_at = UTC_TIMESTAMP(6), completed_at = UTC_TIMESTAMP(6)
WHERE id = :id
SQL);
        $statement->execute([
            'error_code' => substr($code, 0, 100),
            'error_message' => substr($message, 0, 1000),
            'id' => $id,
        ]);
    }

    public function findUpdate(int $id): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM system_updates WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function markInstalling(int $id, int $backupId): void
    {
        $statement = $this->connection->prepare("UPDATE system_updates SET status = 'installing', stage = 'applying_files', backup_id = :backup_id, updated_at = UTC_TIMESTAMP(6), error_code = NULL, error_message = NULL WHERE id = :id AND status = 'staged'");
        $statement->execute(['backup_id' => $backupId, 'id' => $id]);
        if ($statement->rowCount() !== 1) throw new \RuntimeException('The staged update could not enter the installation state.');
    }

    public function markInstalled(int $id, array $manifest, int $backupId, ?string $adminId): void
    {
        $state = $this->systemState();
        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare("UPDATE system_updates SET status = 'installed', stage = 'complete', updated_at = UTC_TIMESTAMP(6), completed_at = UTC_TIMESTAMP(6), error_code = NULL, error_message = NULL WHERE id = :id AND status = 'installing'");
            $statement->execute(['id' => $id]);
            if ($statement->rowCount() !== 1) throw new \RuntimeException('The update record could not be finalized.');

            $this->connection->prepare('UPDATE system_state SET app_version = :version WHERE id = 1')
                ->execute(['version' => (string) $manifest['version']]);
            $release = $this->connection->prepare(<<<'SQL'
INSERT INTO system_releases (version, commit_sha, schema_version, source, update_id, backup_id, installed_by, installed_at)
VALUES (:version, :commit_sha, :schema_version, 'update', :update_id, :backup_id, :installed_by, UTC_TIMESTAMP(6))
SQL);
            $release->execute([
                'version' => (string) $manifest['version'],
                'commit_sha' => (string) $manifest['commit'],
                'schema_version' => $state['schema_version'],
                'update_id' => $id,
                'backup_id' => $backupId,
                'installed_by' => $adminId,
            ]);
            $this->connection->commit();
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $error;
        }
    }

    public function rollbackTarget(int $releaseId): ?array
    {
        $statement = $this->connection->prepare(<<<'SQL'
SELECT target.id, target.version, target.commit_sha, target.schema_version,
       next_release.id AS backup_release_id, next_release.backup_id, next_release.update_id
FROM system_releases target
JOIN system_releases next_release
  ON next_release.id > target.id AND next_release.backup_id IS NOT NULL
WHERE target.id = :release_id
ORDER BY next_release.id ASC
LIMIT 1
SQL);
        $statement->execute(['release_id' => $releaseId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function recordRollback(array $target, ?string $adminId, int $safetyBackupId): void
    {
        $this->connection->prepare('UPDATE system_state SET app_version = :version WHERE id = 1')
            ->execute(['version' => (string) $target['version']]);
        $schemaVersion = (int) $this->connection->query('SELECT schema_version FROM system_state WHERE id = 1')->fetchColumn();
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO system_releases (version, commit_sha, schema_version, source, backup_id, installed_by, installed_at)
VALUES (:version, :commit_sha, :schema_version, 'rollback', :backup_id, :installed_by, UTC_TIMESTAMP(6))
SQL);
        $statement->execute([
            'version' => (string) $target['version'],
            'commit_sha' => $target['commit_sha'] === null ? null : (string) $target['commit_sha'],
            'schema_version' => $schemaVersion,
            'backup_id' => $safetyBackupId,
            'installed_by' => $adminId,
        ]);
        if ((int) ($target['update_id'] ?? 0) > 0) {
            $this->connection->prepare("UPDATE system_updates SET status = 'rolled_back', stage = 'rolled_back', updated_at = UTC_TIMESTAMP(6), completed_at = UTC_TIMESTAMP(6) WHERE id = :id")
                ->execute(['id' => (int) $target['update_id']]);
        }
    }

    /** @return array{updates: list<array<string, mixed>>, releases: list<array<string, mixed>>} */
    public function captureSystemHistory(): array
    {
        return [
            'updates' => $this->connection->query('SELECT * FROM system_updates ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'releases' => $this->connection->query('SELECT * FROM system_releases ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /** @param array{updates: list<array<string, mixed>>, releases: list<array<string, mixed>>} $history */
    public function restoreSystemHistory(array $history): void
    {
        $updateStatement = $this->connection->prepare(<<<'SQL'
INSERT INTO system_updates (
    id, from_version, target_version, commit_sha, status, stage, manifest_sha256, manifest_json,
    manifest_signature, archive_path, archive_sha256, backup_id, started_by, error_code, error_message,
    created_at, updated_at, completed_at
) VALUES (
    :id, :from_version, :target_version, :commit_sha, :status, :stage, :manifest_sha256, :manifest_json,
    :manifest_signature, :archive_path, :archive_sha256, :backup_id, :started_by, :error_code, :error_message,
    :created_at, :updated_at, :completed_at
)
ON DUPLICATE KEY UPDATE
    from_version = VALUES(from_version), target_version = VALUES(target_version), commit_sha = VALUES(commit_sha),
    status = VALUES(status), stage = VALUES(stage), manifest_sha256 = VALUES(manifest_sha256),
    manifest_json = VALUES(manifest_json), manifest_signature = VALUES(manifest_signature),
    archive_path = VALUES(archive_path), archive_sha256 = VALUES(archive_sha256), backup_id = VALUES(backup_id),
    started_by = VALUES(started_by), error_code = VALUES(error_code), error_message = VALUES(error_message),
    created_at = VALUES(created_at), updated_at = VALUES(updated_at), completed_at = VALUES(completed_at)
SQL);
        foreach ($history['updates'] as $row) {
            $startedBy = $row['started_by'] ?? null;
            if (is_string($startedBy) && !$this->adminExists($startedBy)) $startedBy = null;
            $updateStatement->execute([
                'id' => (int) $row['id'],
                'from_version' => $row['from_version'],
                'target_version' => $row['target_version'],
                'commit_sha' => $row['commit_sha'],
                'status' => $row['status'],
                'stage' => $row['stage'],
                'manifest_sha256' => $row['manifest_sha256'],
                'manifest_json' => $row['manifest_json'],
                'manifest_signature' => $row['manifest_signature'],
                'archive_path' => $row['archive_path'],
                'archive_sha256' => $row['archive_sha256'],
                'backup_id' => $row['backup_id'],
                'started_by' => $startedBy,
                'error_code' => $row['error_code'],
                'error_message' => $row['error_message'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'completed_at' => $row['completed_at'],
            ]);
        }

        $releaseStatement = $this->connection->prepare(<<<'SQL'
INSERT INTO system_releases (
    id, version, commit_sha, schema_version, source, update_id, backup_id, installed_by, installed_at
) VALUES (
    :id, :version, :commit_sha, :schema_version, :source, :update_id, :backup_id, :installed_by, :installed_at
)
ON DUPLICATE KEY UPDATE
    version = VALUES(version), commit_sha = VALUES(commit_sha), schema_version = VALUES(schema_version),
    source = VALUES(source), update_id = VALUES(update_id), backup_id = VALUES(backup_id),
    installed_by = VALUES(installed_by), installed_at = VALUES(installed_at)
SQL);
        foreach ($history['releases'] as $row) {
            $installedBy = $row['installed_by'] ?? null;
            if (is_string($installedBy) && !$this->adminExists($installedBy)) $installedBy = null;
            $releaseStatement->execute([
                'id' => (int) $row['id'],
                'version' => $row['version'],
                'commit_sha' => $row['commit_sha'],
                'schema_version' => (int) $row['schema_version'],
                'source' => $row['source'],
                'update_id' => $row['update_id'],
                'backup_id' => $row['backup_id'],
                'installed_by' => $installedBy,
                'installed_at' => $row['installed_at'],
            ]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function updateHistory(int $limit = 30): array
    {
        $statement = $this->connection->prepare(<<<'SQL'
SELECT id, from_version, target_version, commit_sha, status, stage,
       archive_sha256, started_by, error_code, created_at, updated_at, completed_at
FROM system_updates
ORDER BY id DESC
LIMIT :limit
SQL);
        $statement->bindValue('limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $statement->execute();
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'from_version' => (string) $row['from_version'],
            'target_version' => (string) $row['target_version'],
            'commit_sha' => $row['commit_sha'] === null ? null : (string) $row['commit_sha'],
            'status' => (string) $row['status'],
            'stage' => $row['stage'] === null ? null : (string) $row['stage'],
            'archive_sha256' => $row['archive_sha256'] === null ? null : (string) $row['archive_sha256'],
            'started_by' => $row['started_by'] === null ? null : (string) $row['started_by'],
            'error_code' => $row['error_code'] === null ? null : (string) $row['error_code'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'completed_at' => $row['completed_at'] === null ? null : (string) $row['completed_at'],
        ], $statement->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function releaseHistory(int $limit = 30): array
    {
        $statement = $this->connection->prepare(<<<'SQL'
SELECT r.id, r.version, r.commit_sha, r.schema_version, r.source,
       r.installed_at, u.display_name AS installed_by_name,
       EXISTS (SELECT 1 FROM system_releases newer WHERE newer.id > r.id AND newer.backup_id IS NOT NULL) AS rollback_available
FROM system_releases r
LEFT JOIN admin_users u ON u.id = r.installed_by
ORDER BY r.id DESC
LIMIT :limit
SQL);
        $statement->bindValue('limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $statement->execute();
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'version' => (string) $row['version'],
            'commit_sha' => $row['commit_sha'] === null ? null : (string) $row['commit_sha'],
            'schema_version' => (int) $row['schema_version'],
            'source' => (string) $row['source'],
            'installed_at' => (string) $row['installed_at'],
            'installed_by_name' => $row['installed_by_name'] === null ? null : (string) $row['installed_by_name'],
            'rollback_available' => (bool) $row['rollback_available'],
        ], $statement->fetchAll());
    }

    private function adminExists(string $adminId): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM admin_users WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $adminId]);
        return $statement->fetchColumn() !== false;
    }
}
