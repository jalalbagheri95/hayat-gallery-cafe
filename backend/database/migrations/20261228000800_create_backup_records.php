<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        $connection->exec(<<<'SQL'
ALTER TABLE system_state
    ADD COLUMN operation_token CHAR(36) NULL AFTER maintenance_mode,
    ADD COLUMN operation_type VARCHAR(32) NULL AFTER operation_token,
    ADD COLUMN operation_started_at DATETIME(6) NULL AFTER operation_type
SQL);

        $connection->exec(<<<'SQL'
CREATE TABLE backup_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    backup_uuid CHAR(36) NOT NULL,
    file_name VARCHAR(190) NOT NULL,
    relative_path VARCHAR(500) NOT NULL,
    backup_type VARCHAR(24) NOT NULL,
    encryption_mode VARCHAR(16) NOT NULL,
    app_version VARCHAR(40) NOT NULL,
    schema_version INT UNSIGNED NOT NULL,
    archive_sha256 CHAR(64) NOT NULL,
    file_count INT UNSIGNED NOT NULL DEFAULT 0,
    table_count INT UNSIGNED NOT NULL DEFAULT 0,
    total_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    manifest_json LONGTEXT NULL,
    status VARCHAR(16) NOT NULL,
    created_by CHAR(36) NULL,
    created_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) NULL,
    restored_at DATETIME(6) NULL,
    error_code VARCHAR(100) NULL,
    error_message VARCHAR(1000) NULL,
    CONSTRAINT backup_records_uuid_unique UNIQUE (backup_uuid),
    CONSTRAINT backup_records_type_check CHECK (backup_type IN ('manual', 'pre_update', 'pre_restore', 'rollback', 'restore')),
    CONSTRAINT backup_records_encryption_check CHECK (encryption_mode IN ('passphrase', 'machine')),
    CONSTRAINT backup_records_status_check CHECK (status IN ('creating', 'ready', 'restoring', 'restored', 'failed')),
    CONSTRAINT backup_records_created_by_fk FOREIGN KEY (created_by) REFERENCES admin_users(id) ON DELETE SET NULL,
    KEY backup_records_created_at_idx (created_at),
    KEY backup_records_type_status_idx (backup_type, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec(<<<'SQL'
ALTER TABLE system_updates
    ADD COLUMN manifest_signature LONGBLOB NULL AFTER manifest_json,
    ADD COLUMN backup_id BIGINT UNSIGNED NULL AFTER started_by,
    ADD CONSTRAINT system_updates_backup_fk FOREIGN KEY (backup_id) REFERENCES backup_records(id) ON DELETE SET NULL
SQL);

        $connection->exec(<<<'SQL'
ALTER TABLE system_releases
    ADD COLUMN backup_id BIGINT UNSIGNED NULL AFTER update_id,
    ADD CONSTRAINT system_releases_backup_fk FOREIGN KEY (backup_id) REFERENCES backup_records(id) ON DELETE SET NULL
SQL);

        $connection->exec('UPDATE system_state SET schema_version = 8 WHERE id = 1');
        $connection->exec("UPDATE system_releases SET schema_version = 8 WHERE source = 'initial'");
    }
};
