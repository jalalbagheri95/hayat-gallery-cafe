<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Application;

use Hayat\Core\Http\HttpException;
use PDO;

final class MaintenanceLock
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function acquire(string $operation): string
    {
        if (!in_array($operation, ['backup', 'restore', 'update', 'rollback'], true)) {
            throw new \InvalidArgumentException('Unsupported maintenance operation.');
        }
        $token = bin2hex(random_bytes(18));
        try {
            $statement = $this->connection->prepare(
                'UPDATE system_state SET maintenance_mode = 1, operation_token = :token, operation_type = :operation, operation_started_at = UTC_TIMESTAMP(6) WHERE id = 1 AND maintenance_mode = 0 AND operation_token IS NULL'
            );
            $statement->execute(['token' => $token, 'operation' => $operation]);
        } catch (\PDOException) {
            // Older installed schemas only have the maintenance_mode flag.
            $statement = $this->connection->prepare('UPDATE system_state SET maintenance_mode = 1 WHERE id = 1 AND maintenance_mode = 0');
            $statement->execute();
        }
        if ($statement->rowCount() !== 1) {
            throw new HttpException(409, 'maintenance_operation_locked', 'Another backup, restore or update operation is already running.');
        }
        return $token;
    }

    public function release(string $token): void
    {
        try {
            $statement = $this->connection->prepare(
                'UPDATE system_state SET maintenance_mode = 0, operation_token = NULL, operation_type = NULL, operation_started_at = NULL WHERE id = 1 AND operation_token = :token'
            );
            $statement->execute(['token' => $token]);
        } catch (\PDOException) {
            $statement = $this->connection->prepare('UPDATE system_state SET maintenance_mode = 0 WHERE id = 1 AND maintenance_mode = 1');
            $statement->execute();
        }
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('The maintenance lock could not be released.');
        }
    }

    public function isActive(): bool
    {
        $value = $this->connection->query('SELECT maintenance_mode FROM system_state WHERE id = 1')->fetchColumn();
        return (int) $value === 1;
    }

    public function assertOwned(string $token): void
    {
        try {
            $statement = $this->connection->prepare('SELECT 1 FROM system_state WHERE id = 1 AND maintenance_mode = 1 AND operation_token = :token');
            $statement->execute(['token' => $token]);
            if ($statement->fetchColumn() === false) {
                $legacyLock = $this->connection->query('SELECT maintenance_mode, operation_token FROM system_state WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
                if (!is_array($legacyLock) || (int) $legacyLock['maintenance_mode'] !== 1 || $legacyLock['operation_token'] !== null) {
                    throw new \RuntimeException('The maintenance lock is not owned by this operation.');
                }
            }
        } catch (\PDOException) {
            if (!$this->isActive()) throw new \RuntimeException('The maintenance lock is not active for this operation.');
        }
    }

    public function clearAfterVerifiedRestore(): void
    {
        try {
            $this->connection->exec('UPDATE system_state SET maintenance_mode = 0, operation_token = NULL, operation_type = NULL, operation_started_at = NULL WHERE id = 1');
        } catch (\PDOException) {
            $this->connection->exec('UPDATE system_state SET maintenance_mode = 0 WHERE id = 1');
        }
    }
}
