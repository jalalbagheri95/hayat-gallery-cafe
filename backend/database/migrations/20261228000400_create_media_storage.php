<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS media_files (
    id CHAR(36) NOT NULL PRIMARY KEY,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(120) NOT NULL,
    relative_path VARCHAR(500) NOT NULL,
    public_url VARCHAR(2048) NOT NULL,
    media_type VARCHAR(20) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    extension VARCHAR(12) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    width INT UNSIGNED NULL,
    height INT UNSIGNED NULL,
    uploaded_by CHAR(36) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    UNIQUE KEY media_files_stored_name_unique (stored_name),
    UNIQUE KEY media_files_relative_path_unique (relative_path),
    KEY media_files_type_created_idx (media_type, created_at),
    KEY media_files_deleted_idx (deleted_at),
    CONSTRAINT media_files_uploaded_by_fk FOREIGN KEY (uploaded_by) REFERENCES admin_users(id) ON DELETE SET NULL,
    CONSTRAINT media_files_type_check CHECK (media_type IN ('image', 'video', 'font'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec(<<<'SQL'
ALTER TABLE menu_categories
    ADD COLUMN image_media_id CHAR(36) NULL AFTER image_url,
    ADD KEY menu_categories_image_media_idx (image_media_id),
    ADD CONSTRAINT menu_categories_image_media_fk FOREIGN KEY (image_media_id) REFERENCES media_files(id) ON DELETE RESTRICT
SQL);

        $connection->exec(<<<'SQL'
ALTER TABLE menu_products
    ADD COLUMN image_media_id CHAR(36) NULL AFTER image_url,
    ADD KEY menu_products_image_media_idx (image_media_id),
    ADD CONSTRAINT menu_products_image_media_fk FOREIGN KEY (image_media_id) REFERENCES media_files(id) ON DELETE RESTRICT
SQL);

        $connection->exec(<<<'SQL'
ALTER TABLE menu_settings
    ADD COLUMN logo_media_id CHAR(36) NULL AFTER logo_url,
    ADD COLUMN hero_image_media_id CHAR(36) NULL AFTER hero_image_url,
    ADD COLUMN hero_video_media_id CHAR(36) NULL AFTER hero_video_url,
    ADD COLUMN gallery_image_1_media_id CHAR(36) NULL AFTER gallery_image_1_url,
    ADD COLUMN gallery_image_2_media_id CHAR(36) NULL AFTER gallery_image_2_url,
    ADD KEY menu_settings_logo_media_idx (logo_media_id),
    ADD KEY menu_settings_hero_image_media_idx (hero_image_media_id),
    ADD KEY menu_settings_hero_video_media_idx (hero_video_media_id),
    ADD KEY menu_settings_gallery_1_media_idx (gallery_image_1_media_id),
    ADD KEY menu_settings_gallery_2_media_idx (gallery_image_2_media_id),
    ADD CONSTRAINT menu_settings_logo_media_fk FOREIGN KEY (logo_media_id) REFERENCES media_files(id) ON DELETE RESTRICT,
    ADD CONSTRAINT menu_settings_hero_image_media_fk FOREIGN KEY (hero_image_media_id) REFERENCES media_files(id) ON DELETE RESTRICT,
    ADD CONSTRAINT menu_settings_hero_video_media_fk FOREIGN KEY (hero_video_media_id) REFERENCES media_files(id) ON DELETE RESTRICT,
    ADD CONSTRAINT menu_settings_gallery_1_media_fk FOREIGN KEY (gallery_image_1_media_id) REFERENCES media_files(id) ON DELETE RESTRICT,
    ADD CONSTRAINT menu_settings_gallery_2_media_fk FOREIGN KEY (gallery_image_2_media_id) REFERENCES media_files(id) ON DELETE RESTRICT
SQL);

        $connection->exec('UPDATE system_state SET schema_version = 4 WHERE id = 1');
    }
};
