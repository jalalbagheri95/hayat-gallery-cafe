<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Infrastructure;

use PDO;

final class UpdateRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /** @return array{app_version: string, schema_version: int, draft_version: int, database_version: string} */
    public function systemState(): array
    {
        $row = $this->connection->query('SELECT app_version, schema_version, draft_version FROM system_state WHERE id = 1')->fetch();
        if (!is_array($row)) {
            throw new \RuntimeException('System state is not initialized.');
        }
        return [
            'app_version' => (string) $row['app_version'],
            'schema_version' => (int) $row['schema_version'],
            'draft_version' => (int) $row['draft_version'],
            'database_version' => (string) $this->connection->query('SELECT VERSION()')->fetchColumn(),
        ];
    }

    /** @param array<string, mixed> $manifest */
    public function createCheck(array $manifest, string $rawManifest, string $status, ?string $adminId): int
    {
        $state = $this->systemState();
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO system_updates (
    from_version, target_version, commit_sha, status, stage,
    manifest_sha256, manifest_json, started_by, created_at, updated_at
) VALUES (
    :from_version, :target_version, :commit_sha, :status, 'manifest_verified',
    :manifest_sha256, :manifest_json, :started_by, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
)
SQL);
        $statement->execute([
            'from_version' => $state['app_version'],
            'target_version' => (string) $manifest['version'],
            'commit_sha' => (string) $manifest['commit'],
            'status' => $status,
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
       r.installed_at, u.display_name AS installed_by_name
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
        ], $statement->fetchAll());
    }
}
