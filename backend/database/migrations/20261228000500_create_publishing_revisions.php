<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        $connection->exec('ALTER TABLE system_state ADD COLUMN draft_version BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER schema_version');

        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS menu_revisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    version_label VARCHAR(40) NOT NULL,
    summary VARCHAR(500) NOT NULL DEFAULT '',
    snapshot_json LONGTEXT NOT NULL,
    snapshot_sha256 CHAR(64) NOT NULL,
    draft_version BIGINT UNSIGNED NOT NULL,
    schema_version INT UNSIGNED NOT NULL,
    published_by CHAR(36) NOT NULL,
    published_at DATETIME(6) NOT NULL,
    CONSTRAINT menu_revisions_snapshot_json CHECK (JSON_VALID(snapshot_json)),
    CONSTRAINT menu_revisions_published_by_fk FOREIGN KEY (published_by) REFERENCES admin_users(id) ON DELETE RESTRICT,
    KEY menu_revisions_published_at_idx (published_at),
    KEY menu_revisions_published_by_idx (published_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec(<<<'SQL'
ALTER TABLE public_menu
    ADD COLUMN revision_id BIGINT UNSIGNED NOT NULL AFTER id,
    ADD COLUMN snapshot_sha256 CHAR(64) NOT NULL AFTER snapshot_json,
    ADD KEY public_menu_revision_idx (revision_id),
    ADD CONSTRAINT public_menu_revision_fk FOREIGN KEY (revision_id) REFERENCES menu_revisions(id) ON DELETE RESTRICT
SQL);

        $connection->exec("CREATE TRIGGER menu_revisions_immutable_update BEFORE UPDATE ON menu_revisions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Menu revisions are immutable'");
        $connection->exec("CREATE TRIGGER menu_revisions_immutable_delete BEFORE DELETE ON menu_revisions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Menu revisions are immutable'");

        $connection->exec('CREATE TRIGGER menu_categories_draft_ai AFTER INSERT ON menu_categories FOR EACH ROW UPDATE system_state SET draft_version = draft_version + 1 WHERE id = 1');
        $connection->exec('CREATE TRIGGER menu_categories_draft_au AFTER UPDATE ON menu_categories FOR EACH ROW UPDATE system_state SET draft_version = draft_version + 1 WHERE id = 1');
        $connection->exec('CREATE TRIGGER menu_categories_draft_ad AFTER DELETE ON menu_categories FOR EACH ROW UPDATE system_state SET draft_version = draft_version + 1 WHERE id = 1');
        $connection->exec('CREATE TRIGGER menu_products_draft_ai AFTER INSERT ON menu_products FOR EACH ROW UPDATE system_state SET draft_version = draft_version + 1 WHERE id = 1');
        $connection->exec('CREATE TRIGGER menu_products_draft_au AFTER UPDATE ON menu_products FOR EACH ROW UPDATE system_state SET draft_version = draft_version + 1 WHERE id = 1');
        $connection->exec('CREATE TRIGGER menu_products_draft_ad AFTER DELETE ON menu_products FOR EACH ROW UPDATE system_state SET draft_version = draft_version + 1 WHERE id = 1');
        $connection->exec('CREATE TRIGGER menu_settings_draft_au AFTER UPDATE ON menu_settings FOR EACH ROW UPDATE system_state SET draft_version = draft_version + 1 WHERE id = 1');

        $connection->exec('UPDATE system_state SET schema_version = 5 WHERE id = 1');
    }
};
