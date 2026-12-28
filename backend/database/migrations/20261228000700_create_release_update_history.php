<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS system_updates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    from_version VARCHAR(40) NOT NULL,
    target_version VARCHAR(40) NOT NULL,
    commit_sha VARCHAR(64) NULL,
    status VARCHAR(20) NOT NULL,
    stage VARCHAR(32) NULL,
    archive_path VARCHAR(500) NULL,
    archive_sha256 CHAR(64) NULL,
    manifest_sha256 CHAR(64) NOT NULL,
    manifest_json LONGTEXT NOT NULL,
    started_by CHAR(36) NULL,
    error_code VARCHAR(100) NULL,
    error_message VARCHAR(1000) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) NULL,
    KEY system_updates_status_created_idx (status, created_at),
    KEY system_updates_created_idx (created_at),
    CONSTRAINT system_updates_status_check CHECK (status IN ('checked', 'incompatible', 'staged', 'installing', 'installed', 'failed', 'rolled_back')),
    CONSTRAINT system_updates_started_by_fk FOREIGN KEY (started_by) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS system_releases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    version VARCHAR(40) NOT NULL,
    commit_sha VARCHAR(64) NULL,
    schema_version BIGINT UNSIGNED NOT NULL,
    source VARCHAR(20) NOT NULL,
    update_id BIGINT UNSIGNED NULL,
    installed_by CHAR(36) NULL,
    installed_at DATETIME(6) NOT NULL,
    KEY system_releases_version_idx (version),
    KEY system_releases_installed_idx (installed_at),
    CONSTRAINT system_releases_source_check CHECK (source IN ('initial', 'update', 'rollback', 'restore')),
    CONSTRAINT system_releases_update_fk FOREIGN KEY (update_id) REFERENCES system_updates(id) ON DELETE SET NULL,
    CONSTRAINT system_releases_installed_by_fk FOREIGN KEY (installed_by) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec('UPDATE system_state SET schema_version = 7 WHERE id = 1');

        $connection->exec(<<<'SQL'
INSERT INTO system_releases (version, schema_version, source, installed_at)
SELECT app_version, schema_version, 'initial', UTC_TIMESTAMP(6)
FROM system_state
WHERE id = 1
  AND NOT EXISTS (SELECT 1 FROM system_releases WHERE source = 'initial')
SQL);
    }
};
