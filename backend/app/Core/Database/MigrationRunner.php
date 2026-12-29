<?php

declare(strict_types=1);

namespace Hayat\Core\Database;

use PDO;

final class MigrationRunner
{
    public function __construct(
        private readonly PDO $connection,
        private readonly string $directory,
    ) {
    }

    /** @return list<string> Migration filenames applied by this invocation. */
    public function migrate(): array
    {
        $this->ensureTrackingTable();
        $files = glob(rtrim($this->directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.php') ?: [];
        sort($files, SORT_STRING);

        $appliedNow = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (!preg_match('/^\d{14}_[a-z0-9_]+\.php$/', $name)) {
                throw new \RuntimeException(sprintf('Invalid migration filename: %s', $name));
            }

            $checksum = hash_file('sha256', $file);
            if (!is_string($checksum)) {
                throw new \RuntimeException(sprintf('Cannot calculate migration checksum: %s', $name));
            }

            $existing = $this->findMigration($name);
            if ($existing !== null) {
                if (!hash_equals((string) $existing['checksum'], $checksum)) {
                    throw new \RuntimeException(sprintf('Applied migration was modified: %s', $name));
                }
                if ($existing['status'] !== 'applied') {
                    throw new \RuntimeException(sprintf(
                        'Migration %s is in state "%s". Manual recovery is required before continuing.',
                        $name,
                        (string) $existing['status'],
                    ));
                }
                continue;
            }

            $this->markRunning($name, $checksum);
            try {
                $migration = require $file;
                if (!$migration instanceof MigrationInterface) {
                    throw new \RuntimeException(sprintf('Migration must return an instance of %s.', MigrationInterface::class));
                }

                // MySQL-family DDL may implicitly commit. A failed migration is recorded
                // and intentionally blocks automatic retries until it is reviewed.
                $migration->up($this->connection);
                $this->markApplied($name);
                $appliedNow[] = $name;
            } catch (\Throwable $error) {
                $this->markFailed($name, $error->getMessage());
                throw new \RuntimeException(sprintf('Migration failed: %s', $name), 0, $error);
            }
        }

        return $appliedNow;
    }

    private function ensureTrackingTable(): void
    {
        $this->connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS schema_migrations (
    migration VARCHAR(190) NOT NULL PRIMARY KEY,
    checksum CHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL,
    started_at DATETIME(6) NOT NULL,
    finished_at DATETIME(6) NULL,
    error_message TEXT NULL,
    CONSTRAINT schema_migrations_status_check CHECK (status IN ('running', 'applied', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    /** @return array<string, mixed>|null */
    private function findMigration(string $name): ?array
    {
        $statement = $this->connection->prepare('SELECT migration, checksum, status FROM schema_migrations WHERE migration = :migration');
        $statement->execute(['migration' => $name]);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    private function markRunning(string $name, string $checksum): void
    {
        $statement = $this->connection->prepare(
            "INSERT INTO schema_migrations (migration, checksum, status, started_at) VALUES (:migration, :checksum, 'running', UTC_TIMESTAMP(6))",
        );
        $statement->execute(['migration' => $name, 'checksum' => $checksum]);
    }

    private function markApplied(string $name): void
    {
        $statement = $this->connection->prepare(
            "UPDATE schema_migrations SET status = 'applied', finished_at = UTC_TIMESTAMP(6), error_message = NULL WHERE migration = :migration",
        );
        $statement->execute(['migration' => $name]);
    }

    private function markFailed(string $name, string $message): void
    {
        $statement = $this->connection->prepare(
            "UPDATE schema_migrations SET status = 'failed', finished_at = UTC_TIMESTAMP(6), error_message = :message WHERE migration = :migration",
        );
        $statement->execute(['migration' => $name, 'message' => substr($message, 0, 4000)]);
    }
}
