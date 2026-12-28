<?php

declare(strict_types=1);

namespace Hayat\Modules\Menu\Infrastructure;

use Hayat\Core\Http\HttpException;
use Hayat\Core\Support\Uuid;
use PDO;

final class MenuRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /** @return list<array<string, mixed>> */
    public function categories(): array
    {
        $rows = $this->connection->query('SELECT id, name_fa, name_en, image_url, image_media_id, sort_order, is_active, created_at FROM menu_categories ORDER BY sort_order ASC, created_at ASC')->fetchAll();
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'name_fa' => (string) $row['name_fa'],
            'name_en' => (string) $row['name_en'],
            'image_url' => $row['image_url'] === null ? null : (string) $row['image_url'],
            'image_media_id' => $row['image_media_id'] === null ? null : (string) $row['image_media_id'],
            'sort_order' => (int) $row['sort_order'],
            'is_active' => (bool) $row['is_active'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    /** @return list<array<string, mixed>> */
    public function products(): array
    {
        $rows = $this->connection->query('SELECT id, category_id, name_fa, name_en, description_fa, description_en, price, image_url, image_media_id, variants_json, is_available, is_active, is_featured, sort_order, created_at FROM menu_products ORDER BY sort_order ASC, created_at ASC')->fetchAll();
        return array_map(static function (array $row): array {
            $variants = json_decode((string) $row['variants_json'], true, 64, JSON_THROW_ON_ERROR);
            return [
                'id' => (string) $row['id'],
                'category_id' => $row['category_id'] === null ? null : (string) $row['category_id'],
                'name_fa' => (string) $row['name_fa'],
                'name_en' => (string) $row['name_en'],
                'description_fa' => (string) $row['description_fa'],
                'description_en' => (string) $row['description_en'],
                'price' => $row['price'] === null ? null : (float) $row['price'],
                'image_url' => $row['image_url'] === null ? null : (string) $row['image_url'],
                'image_media_id' => $row['image_media_id'] === null ? null : (string) $row['image_media_id'],
                'variants' => is_array($variants) ? $variants : [],
                'is_available' => (bool) $row['is_available'],
                'is_active' => (bool) $row['is_active'],
                'is_featured' => (bool) $row['is_featured'],
                'sort_order' => (int) $row['sort_order'],
                'created_at' => (string) $row['created_at'],
            ];
        }, $rows);
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $row = $this->connection->query('SELECT * FROM menu_settings WHERE id = 1 LIMIT 1')->fetch();
        if (!is_array($row)) {
            throw new \RuntimeException('The menu settings row is missing. Run database migrations.');
        }
        $design = json_decode((string) $row['design_json'], true, 64, JSON_THROW_ON_ERROR);

        return [
            'id' => 1,
            'cafe_name_fa' => (string) $row['cafe_name_fa'],
            'cafe_name_en' => (string) $row['cafe_name_en'],
            'tagline_fa' => (string) $row['tagline_fa'],
            'tagline_en' => (string) $row['tagline_en'],
            'address_fa' => (string) $row['address_fa'],
            'address_en' => (string) $row['address_en'],
            'logo_url' => (string) $row['logo_url'],
            'logo_media_id' => $row['logo_media_id'] === null ? null : (string) $row['logo_media_id'],
            'hero_image_url' => (string) $row['hero_image_url'],
            'hero_image_media_id' => $row['hero_image_media_id'] === null ? null : (string) $row['hero_image_media_id'],
            'hero_video_url' => (string) $row['hero_video_url'],
            'hero_video_media_id' => $row['hero_video_media_id'] === null ? null : (string) $row['hero_video_media_id'],
            'gallery_image_1_url' => (string) $row['gallery_image_1_url'],
            'gallery_image_1_media_id' => $row['gallery_image_1_media_id'] === null ? null : (string) $row['gallery_image_1_media_id'],
            'gallery_image_2_url' => (string) $row['gallery_image_2_url'],
            'gallery_image_2_media_id' => $row['gallery_image_2_media_id'] === null ? null : (string) $row['gallery_image_2_media_id'],
            'currency' => (string) $row['currency'],
            'default_language' => (string) $row['default_language'],
            'show_prices' => (bool) $row['show_prices'],
            'design' => is_array($design) ? $design : [],
        ];
    }

    /** @return array{settings: array<string, mixed>, categories: list<array<string, mixed>>, products: list<array<string, mixed>>} */
    public function draftSnapshot(): array
    {
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction) {
            $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->connection->beginTransaction();
        }
        try {
            $snapshot = [
                'draft_version' => $this->draftVersion(),
                'settings' => $this->settings(),
                'categories' => $this->categories(),
                'products' => $this->products(),
            ];
            if ($ownsTransaction) {
                $this->connection->commit();
            }
            return $snapshot;
        } catch (\Throwable $error) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    /** @return array<string, mixed>|null */
    public function publishedSnapshot(): ?array
    {
        $statement = $this->connection->query('SELECT revision_id, snapshot_json, snapshot_sha256, published_at FROM public_menu WHERE id = 1 LIMIT 1');
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        if (!hash_equals((string) $row['snapshot_sha256'], hash('sha256', (string) $row['snapshot_json']))) {
            throw new \RuntimeException('Published menu snapshot checksum does not match.');
        }
        $snapshot = json_decode((string) $row['snapshot_json'], true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot) || !is_array($snapshot['settings'] ?? null) || !is_array($snapshot['categories'] ?? null) || !is_array($snapshot['products'] ?? null)) {
            throw new \RuntimeException('Published menu snapshot is not a JSON object.');
        }
        if (isset($snapshot['revision_id']) && (int) $snapshot['revision_id'] !== (int) $row['revision_id']) {
            throw new \RuntimeException('Published menu revision reference does not match.');
        }
        $snapshot['revision_id'] = (int) $row['revision_id'];
        $snapshot['published_at'] = (string) $row['published_at'];
        return $snapshot;
    }

    public function draftVersion(): int
    {
        $version = $this->connection->query('SELECT draft_version FROM system_state WHERE id = 1')->fetchColumn();
        if ($version === false) {
            throw new \RuntimeException('System state is missing. Run database migrations.');
        }
        return (int) $version;
    }

    /** @param array{settings: array<string, mixed>, categories: list<array<string, mixed>>, products: list<array<string, mixed>>} $snapshot */
    public function replaceDraftSnapshot(array $snapshot): void
    {
        $this->connection->exec('DELETE FROM menu_products');
        $this->connection->exec('DELETE FROM menu_categories');
        $this->updateSettings($snapshot['settings']);

        $categoryInsert = $this->connection->prepare(
            'INSERT INTO menu_categories (id, name_fa, name_en, image_url, image_media_id, sort_order, is_active) VALUES (:id, :name_fa, :name_en, :image_url, :image_media_id, :sort_order, :is_active)',
        );
        foreach ($snapshot['categories'] as $category) {
            $categoryInsert->execute([
                'id' => $category['id'],
                'name_fa' => $category['name_fa'],
                'name_en' => $category['name_en'],
                'image_url' => $category['image_url'],
                'image_media_id' => $category['image_media_id'],
                'sort_order' => $category['sort_order'],
                'is_active' => $category['is_active'] ? 1 : 0,
            ]);
        }

        $productInsert = $this->connection->prepare(<<<'SQL'
INSERT INTO menu_products (
    id, category_id, name_fa, name_en, description_fa, description_en, price, image_url, image_media_id, variants_json,
    is_available, is_active, is_featured, sort_order
) VALUES (
    :id, :category_id, :name_fa, :name_en, :description_fa, :description_en, :price, :image_url, :image_media_id, :variants_json,
    :is_available, :is_active, :is_featured, :sort_order
)
SQL);
        foreach ($snapshot['products'] as $product) {
            $productInsert->execute($this->productParameters((string) $product['id'], $product));
        }
    }

    public function categoryExists(string $id): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM menu_categories WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        return $statement->fetchColumn() !== false;
    }

    public function categoryHasProducts(string $id): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM menu_products WHERE category_id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        return $statement->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function createCategory(array $data): array
    {
        $id = Uuid::v4();
        $statement = $this->connection->prepare(
            'INSERT INTO menu_categories (id, name_fa, name_en, image_url, image_media_id, sort_order, is_active) VALUES (:id, :name_fa, :name_en, :image_url, :image_media_id, :sort_order, :is_active)',
        );
        $statement->execute(['id' => $id, ...$data, 'is_active' => $data['is_active'] ? 1 : 0]);
        return $this->findCategory($id) ?? throw new \RuntimeException('Created category could not be read.');
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function updateCategory(string $id, array $data): array
    {
        if (!$this->categoryExists($id)) {
            throw new HttpException(404, 'category_not_found', 'Category was not found.');
        }
        $statement = $this->connection->prepare(
            'UPDATE menu_categories SET name_fa = :name_fa, name_en = :name_en, image_url = :image_url, image_media_id = :image_media_id, sort_order = :sort_order, is_active = :is_active WHERE id = :id',
        );
        $statement->execute(['id' => $id, ...$data, 'is_active' => $data['is_active'] ? 1 : 0]);
        return $this->findCategory($id) ?? throw new \RuntimeException('Updated category could not be read.');
    }

    public function deleteCategory(string $id): void
    {
        if (!$this->categoryExists($id)) {
            throw new HttpException(404, 'category_not_found', 'Category was not found.');
        }
        if ($this->categoryHasProducts($id)) {
            throw new HttpException(409, 'category_has_products', 'Move or delete products in this category before deleting it.');
        }
        $statement = $this->connection->prepare('DELETE FROM menu_categories WHERE id = :id');
        $statement->execute(['id' => $id]);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function createProduct(array $data): array
    {
        $id = Uuid::v4();
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO menu_products (
    id, category_id, name_fa, name_en, description_fa, description_en, price, image_url, image_media_id, variants_json,
    is_available, is_active, is_featured, sort_order
) VALUES (
    :id, :category_id, :name_fa, :name_en, :description_fa, :description_en, :price, :image_url, :image_media_id, :variants_json,
    :is_available, :is_active, :is_featured, :sort_order
)
SQL);
        $statement->execute($this->productParameters($id, $data));
        return $this->findProduct($id) ?? throw new \RuntimeException('Created product could not be read.');
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function updateProduct(string $id, array $data): array
    {
        if (!$this->productExists($id)) {
            throw new HttpException(404, 'product_not_found', 'Product was not found.');
        }
        $statement = $this->connection->prepare(<<<'SQL'
UPDATE menu_products SET
    category_id = :category_id, name_fa = :name_fa, name_en = :name_en,
    description_fa = :description_fa, description_en = :description_en,
    price = :price, image_url = :image_url, image_media_id = :image_media_id, variants_json = :variants_json,
    is_available = :is_available, is_active = :is_active, is_featured = :is_featured,
    sort_order = :sort_order
WHERE id = :id
SQL);
        $statement->execute($this->productParameters($id, $data));
        return $this->findProduct($id) ?? throw new \RuntimeException('Updated product could not be read.');
    }

    public function deleteProduct(string $id): void
    {
        if (!$this->productExists($id)) {
            throw new HttpException(404, 'product_not_found', 'Product was not found.');
        }
        $statement = $this->connection->prepare('DELETE FROM menu_products WHERE id = :id');
        $statement->execute(['id' => $id]);
    }

    /** @param array<string, mixed> $data */
    public function updateSettings(array $data): array
    {
        $statement = $this->connection->prepare(<<<'SQL'
UPDATE menu_settings SET
    cafe_name_fa = :cafe_name_fa, cafe_name_en = :cafe_name_en,
    tagline_fa = :tagline_fa, tagline_en = :tagline_en,
    address_fa = :address_fa, address_en = :address_en,
    logo_url = :logo_url, logo_media_id = :logo_media_id,
    hero_image_url = :hero_image_url, hero_image_media_id = :hero_image_media_id,
    hero_video_url = :hero_video_url, hero_video_media_id = :hero_video_media_id,
    gallery_image_1_url = :gallery_image_1_url, gallery_image_1_media_id = :gallery_image_1_media_id,
    gallery_image_2_url = :gallery_image_2_url, gallery_image_2_media_id = :gallery_image_2_media_id,
    currency = :currency, default_language = :default_language, show_prices = :show_prices,
    design_json = :design_json
WHERE id = 1
SQL);
        $statement->execute([
            ...array_diff_key($data, ['design' => true]),
            'show_prices' => $data['show_prices'] ? 1 : 0,
            'design_json' => json_encode($data['design'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        return $this->settings();
    }

    public function productExists(string $id): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM menu_products WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        return $statement->fetchColumn() !== false;
    }

    public function moveProduct(string $id, int $direction): bool
    {
        if (!in_array($direction, [-1, 1], true)) {
            throw new HttpException(422, 'invalid_move_direction', 'Move direction must be -1 or 1.');
        }
        $this->connection->beginTransaction();
        try {
            $lookup = $this->connection->prepare('SELECT category_id FROM menu_products WHERE id = :id LIMIT 1');
            $lookup->execute(['id' => $id]);
            $categoryId = $lookup->fetchColumn();
            if ($categoryId === false) {
                throw new HttpException(404, 'product_not_found', 'Product was not found.');
            }
            $sql = 'SELECT id FROM menu_products WHERE category_id ' . ($categoryId === null ? 'IS NULL' : '= :category_id') . ' ORDER BY sort_order ASC, created_at ASC, id ASC FOR UPDATE';
            $rowsQuery = $this->connection->prepare($sql);
            if ($categoryId === null) {
                $rowsQuery->execute();
            } else {
                $rowsQuery->execute(['category_id' => $categoryId]);
            }
            $rows = $rowsQuery->fetchAll();
            $ids = array_map(static fn (array $row): string => (string) $row['id'], $rows);
            $index = array_search($id, $ids, true);
            if (!is_int($index)) {
                throw new HttpException(404, 'product_not_found', 'Product was not found.');
            }
            $target = $index + $direction;
            if (!isset($ids[$target])) {
                $this->connection->commit();
                return false;
            }
            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
            $update = $this->connection->prepare('UPDATE menu_products SET sort_order = :sort_order WHERE id = :id');
            foreach ($ids as $sortOrder => $productId) {
                $update->execute(['id' => $productId, 'sort_order' => $sortOrder]);
            }
            $this->connection->commit();
            return true;
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    public function moveCategory(string $id, int $direction): bool
    {
        if (!in_array($direction, [-1, 1], true)) {
            throw new HttpException(422, 'invalid_move_direction', 'Move direction must be -1 or 1.');
        }
        $this->connection->beginTransaction();
        try {
            $rowsQuery = $this->connection->query('SELECT id FROM menu_categories ORDER BY sort_order ASC, created_at ASC, id ASC FOR UPDATE');
            $rows = $rowsQuery->fetchAll();
            $ids = array_map(static fn (array $row): string => (string) $row['id'], $rows);
            $index = array_search($id, $ids, true);
            if (!is_int($index)) {
                throw new HttpException(404, 'category_not_found', 'Category was not found.');
            }
            $target = $index + $direction;
            if (!isset($ids[$target])) {
                $this->connection->commit();
                return false;
            }
            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
            $update = $this->connection->prepare('UPDATE menu_categories SET sort_order = :sort_order WHERE id = :id');
            foreach ($ids as $sortOrder => $categoryId) {
                $update->execute(['id' => $categoryId, 'sort_order' => $sortOrder]);
            }
            $this->connection->commit();
            return true;
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    public function adjustPrices(float $percent): int
    {
        $statement = $this->connection->prepare('UPDATE menu_products SET price = ROUND(price * (1 + (:percent / 100)), 2) WHERE price IS NOT NULL');
        $statement->execute(['percent' => $percent]);
        return $statement->rowCount();
    }

    /** @return array<string, mixed>|null */
    private function findCategory(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT id, name_fa, name_en, image_url, image_media_id, sort_order, is_active, created_at FROM menu_categories WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        return [
            'id' => (string) $row['id'], 'name_fa' => (string) $row['name_fa'], 'name_en' => (string) $row['name_en'],
            'image_url' => $row['image_url'] === null ? null : (string) $row['image_url'],
            'image_media_id' => $row['image_media_id'] === null ? null : (string) $row['image_media_id'],
            'sort_order' => (int) $row['sort_order'], 'is_active' => (bool) $row['is_active'], 'created_at' => (string) $row['created_at'],
        ];
    }

    /** @return array<string, mixed>|null */
    private function findProduct(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT id, category_id, name_fa, name_en, description_fa, description_en, price, image_url, image_media_id, variants_json, is_available, is_active, is_featured, sort_order, created_at FROM menu_products WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $variants = json_decode((string) $row['variants_json'], true, 64, JSON_THROW_ON_ERROR);
        return [
            'id' => (string) $row['id'], 'category_id' => $row['category_id'] === null ? null : (string) $row['category_id'],
            'name_fa' => (string) $row['name_fa'], 'name_en' => (string) $row['name_en'],
            'description_fa' => (string) $row['description_fa'], 'description_en' => (string) $row['description_en'],
            'price' => $row['price'] === null ? null : (float) $row['price'],
            'image_url' => $row['image_url'] === null ? null : (string) $row['image_url'],
            'image_media_id' => $row['image_media_id'] === null ? null : (string) $row['image_media_id'],
            'variants' => is_array($variants) ? $variants : [], 'is_available' => (bool) $row['is_available'],
            'is_active' => (bool) $row['is_active'], 'is_featured' => (bool) $row['is_featured'],
            'sort_order' => (int) $row['sort_order'], 'created_at' => (string) $row['created_at'],
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function productParameters(string $id, array $data): array
    {
        return [
            'id' => $id,
            'category_id' => $data['category_id'],
            'name_fa' => $data['name_fa'],
            'name_en' => $data['name_en'],
            'description_fa' => $data['description_fa'],
            'description_en' => $data['description_en'],
            'price' => $data['price'],
            'image_url' => $data['image_url'],
            'image_media_id' => $data['image_media_id'],
            'variants_json' => json_encode($data['variants'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'is_available' => $data['is_available'] ? 1 : 0,
            'is_active' => $data['is_active'] ? 1 : 0,
            'is_featured' => $data['is_featured'] ? 1 : 0,
            'sort_order' => $data['sort_order'],
        ];
    }
}
