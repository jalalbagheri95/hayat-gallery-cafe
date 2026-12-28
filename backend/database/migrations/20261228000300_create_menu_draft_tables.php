<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS menu_categories (
    id CHAR(36) NOT NULL PRIMARY KEY,
    name_fa VARCHAR(180) NOT NULL DEFAULT '',
    name_en VARCHAR(180) NOT NULL DEFAULT '',
    image_url VARCHAR(2048) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT menu_categories_has_name CHECK (CHAR_LENGTH(TRIM(name_fa)) > 0 OR CHAR_LENGTH(TRIM(name_en)) > 0),
    KEY menu_categories_sort_idx (is_active, sort_order, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS menu_products (
    id CHAR(36) NOT NULL PRIMARY KEY,
    category_id CHAR(36) NULL,
    name_fa VARCHAR(180) NOT NULL DEFAULT '',
    name_en VARCHAR(180) NOT NULL DEFAULT '',
    description_fa TEXT NOT NULL,
    description_en TEXT NOT NULL,
    price DECIMAL(12,2) NULL,
    image_url VARCHAR(2048) NULL,
    variants_json LONGTEXT NOT NULL,
    is_available TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    is_featured TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT menu_products_has_name CHECK (CHAR_LENGTH(TRIM(name_fa)) > 0 OR CHAR_LENGTH(TRIM(name_en)) > 0),
    CONSTRAINT menu_products_price_nonnegative CHECK (price IS NULL OR price >= 0),
    CONSTRAINT menu_products_variants_json CHECK (JSON_VALID(variants_json)),
    CONSTRAINT menu_products_category_fk FOREIGN KEY (category_id) REFERENCES menu_categories(id) ON DELETE RESTRICT,
    KEY menu_products_category_sort_idx (category_id, is_active, sort_order, created_at),
    KEY menu_products_featured_idx (is_active, is_featured, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS menu_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    cafe_name_fa VARCHAR(160) NOT NULL DEFAULT 'کافه گالری حیاط حیات',
    cafe_name_en VARCHAR(160) NOT NULL DEFAULT 'Hayat Gallery Café',
    tagline_fa VARCHAR(240) NOT NULL DEFAULT 'جایی برای طعم، هنر و زندگی',
    tagline_en VARCHAR(240) NOT NULL DEFAULT 'A place for coffee, art & life',
    address_fa VARCHAR(400) NOT NULL DEFAULT '',
    address_en VARCHAR(400) NOT NULL DEFAULT '',
    logo_url VARCHAR(2048) NOT NULL DEFAULT '/brand/logo.webp',
    hero_image_url VARCHAR(2048) NOT NULL DEFAULT '/brand/courtyard-hero.webp',
    hero_video_url VARCHAR(2048) NOT NULL DEFAULT '',
    gallery_image_1_url VARCHAR(2048) NOT NULL DEFAULT '/brand/gallery-coffee.webp',
    gallery_image_2_url VARCHAR(2048) NOT NULL DEFAULT '/brand/gallery-interior.webp',
    currency VARCHAR(16) NOT NULL DEFAULT 'تومان',
    default_language VARCHAR(2) NOT NULL DEFAULT 'fa',
    show_prices TINYINT(1) NOT NULL DEFAULT 1,
    design_json LONGTEXT NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT menu_settings_singleton CHECK (id = 1),
    CONSTRAINT menu_settings_language_check CHECK (default_language IN ('fa', 'en')),
    CONSTRAINT menu_settings_design_json CHECK (JSON_VALID(design_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec("INSERT IGNORE INTO menu_settings (id, design_json) VALUES (1, '{}')");

        $connection->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS public_menu (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    snapshot_json LONGTEXT NOT NULL,
    published_at DATETIME(6) NOT NULL,
    published_by CHAR(36) NULL,
    CONSTRAINT public_menu_singleton CHECK (id = 1),
    CONSTRAINT public_menu_snapshot_json CHECK (JSON_VALID(snapshot_json)),
    CONSTRAINT public_menu_published_by_fk FOREIGN KEY (published_by) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->exec('UPDATE system_state SET schema_version = 3 WHERE id = 1');
    }
};
