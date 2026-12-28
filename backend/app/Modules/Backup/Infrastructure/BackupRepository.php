<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Infrastructure;

use PDO;

final class BackupRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function create(array $record): int
    {
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO backup_records (
    backup_uuid, file_name, relative_path, backup_type, encryption_mode, app_version, schema_version,
    archive_sha256, file_count, table_count, total_bytes, manifest_json, status, created_by, created_at
) VALUES (
    :backup_uuid, :file_name, :relative_path, :backup_type, :encryption_mode, :app_version, :schema_version,
    :archive_sha256, :file_count, :table_count, :total_bytes, :manifest_json, 'creating', :created_by, UTC_TIMESTAMP(6)
)
SQL);
        $statement->execute($record);
        return (int) $this->connection->lastInsertId();
    }

    public function markReady(int $id, string $sha256, int $bytes, string $manifestJson, ?int $fileCount = null, ?int $tableCount = null): void
    {
        $statement = $this->connection->prepare("UPDATE backup_records SET archive_sha256 = :sha256, total_bytes = :bytes, manifest_json = :manifest, file_count = COALESCE(:files, file_count), table_count = COALESCE(:tables, table_count), status = 'ready', completed_at = UTC_TIMESTAMP(6), error_code = NULL, error_message = NULL WHERE id = :id AND status IN ('creating', 'ready')");
        $statement->execute(['sha256' => $sha256, 'bytes' => $bytes, 'manifest' => $manifestJson, 'files' => $fileCount, 'tables' => $tableCount, 'id' => $id]);
        if ($statement->rowCount() !== 1) throw new \RuntimeException('The backup record could not be finalized.');
    }

    public function recreateReady(array $record): int
    {
        $existing = $this->findByUuid((string) $record['backup_uuid']);
        if (is_array($existing)) {
            if (in_array($existing['status'], ['ready', 'restored'], true)
                && hash_equals((string) $existing['archive_sha256'], (string) $record['archive_sha256'])
            ) {
                return (int) $existing['id'];
            }
            $this->markReady(
                (int) $existing['id'],
                (string) $record['archive_sha256'],
                (int) $record['total_bytes'],
                (string) $record['manifest_json'],
                (int) $record['file_count'],
                (int) $record['table_count'],
            );
            return (int) $existing['id'];
        }

        $createdBy = $record['created_by'] ?? null;
        if (is_string($createdBy)) {
            $actor = $this->connection->prepare('SELECT 1 FROM admin_users WHERE id = :id LIMIT 1');
            $actor->execute(['id' => $createdBy]);
            if ($actor->fetchColumn() === false) $createdBy = null;
        }

        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO backup_records (
    backup_uuid, file_name, relative_path, backup_type, encryption_mode, app_version, schema_version,
    archive_sha256, file_count, table_count, total_bytes, manifest_json, status, created_by,
    created_at, completed_at, restored_at, error_code, error_message
) VALUES (
    :backup_uuid, :file_name, :relative_path, :backup_type, :encryption_mode, :app_version, :schema_version,
    :archive_sha256, :file_count, :table_count, :total_bytes, :manifest_json, 'ready', :created_by,
    :created_at, :completed_at, NULL, NULL, NULL
)
SQL);
        $statement->execute([
            'backup_uuid' => $record['backup_uuid'],
            'file_name' => $record['file_name'],
            'relative_path' => $record['relative_path'],
            'backup_type' => $record['backup_type'],
            'encryption_mode' => $record['encryption_mode'],
            'app_version' => $record['app_version'],
            'schema_version' => $record['schema_version'],
            'archive_sha256' => $record['archive_sha256'],
            'file_count' => $record['file_count'],
            'table_count' => $record['table_count'],
            'total_bytes' => $record['total_bytes'],
            'manifest_json' => $record['manifest_json'],
            'created_by' => $createdBy,
            'created_at' => $record['created_at'],
            'completed_at' => $record['completed_at'],
        ]);
        return (int) $this->connection->lastInsertId();
    }

    public function updateStorage(int $id, string $fileName, string $relativePath, string $sha256, int $bytes, string $manifestJson, int $fileCount, int $tableCount): void
    {
        $statement = $this->connection->prepare(<<<'SQL'
UPDATE backup_records
SET file_name = :file_name, relative_path = :relative_path, archive_sha256 = :sha256,
    total_bytes = :bytes, manifest_json = :manifest, file_count = :files, table_count = :tables,
    status = 'ready', completed_at = UTC_TIMESTAMP(6), error_code = NULL, error_message = NULL
WHERE id = :id AND backup_type = 'manual' AND encryption_mode = 'passphrase'
SQL);
        $statement->execute([
            'id' => $id,
            'file_name' => $fileName,
            'relative_path' => $relativePath,
            'sha256' => $sha256,
            'bytes' => $bytes,
            'manifest' => $manifestJson,
            'files' => $fileCount,
            'tables' => $tableCount,
        ]);
        if ($statement->rowCount() !== 1) throw new \RuntimeException('The uploaded backup record could not be stored safely.');
    }

    /** @return list<array<string, mixed>> */
    public function allForRecovery(): array
    {
        return $this->connection->query('SELECT * FROM backup_records ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<array<string, mixed>> $records */
    public function restoreHistory(array $records): void
    {
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO backup_records (
    id, backup_uuid, file_name, relative_path, backup_type, encryption_mode, app_version, schema_version,
    archive_sha256, file_count, table_count, total_bytes, manifest_json, status, created_by,
    created_at, completed_at, restored_at, error_code, error_message
) VALUES (
    :id, :backup_uuid, :file_name, :relative_path, :backup_type, :encryption_mode, :app_version, :schema_version,
    :archive_sha256, :file_count, :table_count, :total_bytes, :manifest_json, :status, :created_by,
    :created_at, :completed_at, :restored_at, :error_code, :error_message
)
ON DUPLICATE KEY UPDATE
    file_name = VALUES(file_name), relative_path = VALUES(relative_path), backup_type = VALUES(backup_type),
    encryption_mode = VALUES(encryption_mode), app_version = VALUES(app_version), schema_version = VALUES(schema_version),
    archive_sha256 = VALUES(archive_sha256), file_count = VALUES(file_count), table_count = VALUES(table_count),
    total_bytes = VALUES(total_bytes), manifest_json = VALUES(manifest_json), status = VALUES(status),
    created_by = VALUES(created_by), created_at = VALUES(created_at), completed_at = VALUES(completed_at),
    restored_at = VALUES(restored_at), error_code = VALUES(error_code), error_message = VALUES(error_message)
SQL);
        foreach ($records as $record) {
            $createdBy = $record['created_by'] ?? null;
            if (is_string($createdBy)) {
                $actor = $this->connection->prepare('SELECT 1 FROM admin_users WHERE id = :id LIMIT 1');
                $actor->execute(['id' => $createdBy]);
                if ($actor->fetchColumn() === false) $createdBy = null;
            }
            $statement->execute([
                'id' => (int) $record['id'],
                'backup_uuid' => $record['backup_uuid'],
                'file_name' => $record['file_name'],
                'relative_path' => $record['relative_path'],
                'backup_type' => $record['backup_type'],
                'encryption_mode' => $record['encryption_mode'],
                'app_version' => $record['app_version'],
                'schema_version' => (int) $record['schema_version'],
                'archive_sha256' => $record['archive_sha256'],
                'file_count' => (int) $record['file_count'],
                'table_count' => (int) $record['table_count'],
                'total_bytes' => (int) $record['total_bytes'],
                'manifest_json' => $record['manifest_json'],
                'status' => $record['status'],
                'created_by' => $createdBy,
                'created_at' => $record['created_at'],
                'completed_at' => $record['completed_at'],
                'restored_at' => $record['restored_at'],
                'error_code' => $record['error_code'],
                'error_message' => $record['error_message'],
            ]);
        }
    }

    public function markFailed(int $id, string $errorCode, string $message): void
    {
        $statement = $this->connection->prepare("UPDATE backup_records SET status = 'failed', error_code = :code, error_message = :message, completed_at = UTC_TIMESTAMP(6) WHERE id = :id AND status IN ('creating', 'restoring')");
        $statement->execute(['code' => substr($errorCode, 0, 100), 'message' => substr($message, 0, 1000), 'id' => $id]);
    }

    public function find(int $id): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM backup_records WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function findByUuid(string $uuid): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM backup_records WHERE backup_uuid = :uuid LIMIT 1');
        $statement->execute(['uuid' => $uuid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function list(int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $statement = $this->connection->query('SELECT id, backup_uuid, file_name, backup_type, encryption_mode, app_version, schema_version, archive_sha256, file_count, table_count, total_bytes, status, created_at, completed_at, restored_at, error_code FROM backup_records ORDER BY id DESC LIMIT ' . $limit);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markRestoring(int $id): void
    {
        $statement = $this->connection->prepare("UPDATE backup_records SET status = 'restoring' WHERE id = :id AND status IN ('ready', 'restored')");
        $statement->execute(['id' => $id]);
        if ($statement->rowCount() !== 1) throw new \RuntimeException('The selected backup is not ready to restore.');
    }

    public function markRestored(int $id): void
    {
        $statement = $this->connection->prepare("UPDATE backup_records SET status = 'restored', restored_at = UTC_TIMESTAMP(6), error_code = NULL, error_message = NULL WHERE id = :id AND status IN ('creating', 'ready', 'restoring', 'restored')");
        $statement->execute(['id' => $id]);
        if ($statement->rowCount() !== 1) throw new \RuntimeException('The restored backup record could not be finalized.');
    }

    public function attachToUpdate(int $updateId, int $backupId): void
    {
        $statement = $this->connection->prepare('UPDATE system_updates SET backup_id = :backup_id WHERE id = :id');
        $statement->execute(['backup_id' => $backupId, 'id' => $updateId]);
        if ($statement->rowCount() !== 1) throw new \RuntimeException('The pre-update backup could not be linked to its update record.');
    }
}
