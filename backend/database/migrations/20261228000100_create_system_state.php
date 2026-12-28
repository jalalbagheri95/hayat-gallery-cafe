<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS system_state (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    app_version VARCHAR(40) NOT NULL DEFAULT '1.2.3',
    schema_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    maintenance_mode TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT system_state_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $statement = $connection->prepare('INSERT INTO system_state (id, app_version, schema_version) VALUES (1, :version, 1) ON DUPLICATE KEY UPDATE id = VALUES(id)');
        $statement->execute(['version' => '1.2.3']);
    }
};
