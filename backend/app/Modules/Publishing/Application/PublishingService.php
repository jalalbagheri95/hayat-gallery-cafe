<?php

declare(strict_types=1);

namespace Hayat\Modules\Publishing\Application;

use Hayat\Core\Http\HttpException;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Media\Infrastructure\MediaRepository;
use Hayat\Modules\Menu\Application\MenuInputValidator;
use Hayat\Modules\Menu\Infrastructure\MenuRepository;
use Hayat\Modules\Publishing\Infrastructure\RevisionRepository;
use PDO;

final class PublishingService
{
    public function __construct(
        private readonly PDO $connection,
        private readonly MenuRepository $menu,
        private readonly RevisionRepository $revisions,
        private readonly MenuInputValidator $validator,
        private readonly MediaRepository $media,
    ) {
    }

    /** @return array<string, mixed> */
    public function publish(string $adminId, int $expectedDraftVersion, ?int $expectedRevisionId, string $summary): array
    {
        $this->connection->beginTransaction();
        try {
            $state = $this->lockSystemState();
            if ((int) $state['draft_version'] !== $expectedDraftVersion) {
                throw new HttpException(409, 'draft_version_conflict', 'Draft changed since it was loaded. Refresh the editor before publishing.');
            }
            $currentRevision = $this->currentRevisionId();
            if ($currentRevision !== $expectedRevisionId) {
                throw new HttpException(409, 'published_revision_conflict', 'The public menu has changed. Refresh before publishing again.');
            }

            $draft = $this->validateSnapshot($this->menu->draftSnapshot());
            $publishedAt = (string) $this->connection->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $draft['draft_version'] = $expectedDraftVersion;
            $snapshotJson = json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $snapshotHash = hash('sha256', $snapshotJson);
            $versionLabel = 'r' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
            $revisionId = $this->revisions->create(
                $versionLabel,
                $summary,
                $snapshotJson,
                $snapshotHash,
                $expectedDraftVersion,
                (int) $state['schema_version'],
                $adminId,
                $publishedAt,
            );

            $activeCategoryIds = [];
            $publicCategories = [];
            foreach ($draft['categories'] as $category) {
                if ($category['is_active']) {
                    $activeCategoryIds[$category['id']] = true;
                    $publicCategories[] = $category;
                }
            }
            $publicProducts = array_values(array_filter(
                $draft['products'],
                static fn (array $product): bool => $product['is_active'] && isset($activeCategoryIds[$product['category_id']]),
            ));
            $publicSnapshot = [
                'settings' => $draft['settings'],
                'categories' => $publicCategories,
                'products' => $publicProducts,
                'revision_id' => $revisionId,
                'published_at' => $publishedAt,
            ];
            $publicJson = json_encode($publicSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $publish = $this->connection->prepare(<<<'SQL'
INSERT INTO public_menu (id, revision_id, snapshot_json, snapshot_sha256, published_at, published_by)
VALUES (1, :revision_id, :snapshot_json, :snapshot_sha256, :published_at, :published_by)
ON DUPLICATE KEY UPDATE
    revision_id = VALUES(revision_id),
    snapshot_json = VALUES(snapshot_json),
    snapshot_sha256 = VALUES(snapshot_sha256),
    published_at = VALUES(published_at),
    published_by = VALUES(published_by)
SQL);
            $publish->execute([
                'revision_id' => $revisionId,
                'snapshot_json' => $publicJson,
                'snapshot_sha256' => hash('sha256', $publicJson),
                'published_at' => $publishedAt,
                'published_by' => $adminId,
            ]);

            $this->connection->commit();
            return [
                'revision_id' => $revisionId,
                'version_label' => $versionLabel,
                'summary' => $summary,
                'snapshot_sha256' => $snapshotHash,
                'draft_version' => $expectedDraftVersion,
                'published_at' => $publishedAt,
            ];
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    /** @return list<array<string, mixed>> */
    public function revisions(): array
    {
        return $this->revisions->list();
    }

    /** @return array<string, mixed> */
    public function revision(int $id): array
    {
        return $this->revisions->find($id) ?? throw new HttpException(404, 'revision_not_found', 'Menu revision was not found.');
    }

    /** @param array<string, mixed> $rawSnapshot @return array<string, int> */
    public function replaceDraft(array $rawSnapshot, int $expectedDraftVersion): array
    {
        $this->connection->beginTransaction();
        try {
            $state = $this->lockSystemState();
            if ((int) $state['draft_version'] !== $expectedDraftVersion) {
                throw new HttpException(409, 'draft_version_conflict', 'Draft changed since it was loaded. Refresh before importing.');
            }
            $snapshot = $this->validateSnapshot($rawSnapshot);
            $this->menu->replaceDraftSnapshot($snapshot);
            $nextDraftVersion = $this->menu->draftVersion();
            $this->connection->commit();
            return ['draft_version' => $nextDraftVersion];
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    /** @return array<string, mixed> */
    public function restore(int $revisionId, int $expectedDraftVersion): array
    {
        $this->connection->beginTransaction();
        try {
            $state = $this->lockSystemState();
            if ((int) $state['draft_version'] !== $expectedDraftVersion) {
                throw new HttpException(409, 'draft_version_conflict', 'Draft changed since it was loaded. Refresh before restoring a revision.');
            }
            $revision = $this->revisions->find($revisionId);
            if ($revision === null) {
                throw new HttpException(404, 'revision_not_found', 'Menu revision was not found.');
            }
            $snapshot = $this->validateSnapshot($revision['snapshot']);
            $this->menu->replaceDraftSnapshot($snapshot);
            $nextDraftVersion = $this->menu->draftVersion();
            $publicRevisionId = $this->currentRevisionId();
            $this->connection->commit();

            return [
                'restored_revision_id' => $revisionId,
                'draft_version' => $nextDraftVersion,
                'public_revision_id' => $publicRevisionId,
            ];
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    /** @return array<string, mixed> */
    private function lockSystemState(): array
    {
        $statement = $this->connection->query('SELECT schema_version, draft_version FROM system_state WHERE id = 1 FOR UPDATE');
        $state = $statement->fetch();
        if (!is_array($state)) {
            throw new \RuntimeException('System state is missing. Run database migrations.');
        }
        return $state;
    }

    private function currentRevisionId(): ?int
    {
        $statement = $this->connection->query('SELECT revision_id FROM public_menu WHERE id = 1 LIMIT 1');
        $value = $statement->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    /** @param array<string, mixed> $raw @return array{draft_version?: int, settings: array<string, mixed>, categories: list<array<string, mixed>>, products: list<array<string, mixed>>} */
    private function validateSnapshot(array $raw): array
    {
        if (!is_array($raw['settings'] ?? null) || !is_array($raw['categories'] ?? null) || !array_is_list($raw['categories']) || !is_array($raw['products'] ?? null) || !array_is_list($raw['products'])) {
            throw new HttpException(422, 'invalid_draft_snapshot', 'Draft content is incomplete or malformed.');
        }
        $settings = $this->validator->settings($raw['settings']);
        $this->assertMedia($settings['logo_media_id'], 'image');
        $this->assertMedia($settings['hero_image_media_id'], 'image');
        $this->assertMedia($settings['hero_video_media_id'], 'video');
        $this->assertMedia($settings['gallery_image_1_media_id'], 'image');
        $this->assertMedia($settings['gallery_image_2_media_id'], 'image');

        $categories = [];
        $categoryIds = [];
        foreach ($raw['categories'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !Uuid::isValid($row['id'])) {
                throw new HttpException(422, 'invalid_draft_category', 'Draft contains a category with an invalid ID.');
            }
            if (isset($categoryIds[$row['id']])) {
                throw new HttpException(422, 'duplicate_draft_category', 'Draft contains duplicate category IDs.');
            }
            $category = $this->validator->category($row);
            $this->assertMedia($category['image_media_id'], 'image');
            $category['id'] = $row['id'];
            $categories[] = $category;
            $categoryIds[$row['id']] = true;
        }

        $products = [];
        $productIds = [];
        foreach ($raw['products'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !Uuid::isValid($row['id'])) {
                throw new HttpException(422, 'invalid_draft_product', 'Draft contains a product with an invalid ID.');
            }
            if (isset($productIds[$row['id']])) {
                throw new HttpException(422, 'duplicate_draft_product', 'Draft contains duplicate product IDs.');
            }
            $product = $this->validator->product($row);
            if ($product['category_id'] === null || !isset($categoryIds[$product['category_id']])) {
                throw new HttpException(422, 'invalid_product_category', 'Every product must belong to a category in the Draft.');
            }
            $this->assertMedia($product['image_media_id'], 'image');
            $product['price'] = $product['price'] === null ? null : (float) $product['price'];
            foreach ($product['variants'] as &$variant) {
                $variant['price'] = (float) $variant['price'];
            }
            unset($variant);
            $product['id'] = $row['id'];
            $products[] = $product;
            $productIds[$row['id']] = true;
        }

        $snapshot = ['settings' => $settings, 'categories' => $categories, 'products' => $products];
        if (isset($raw['draft_version'])) {
            $snapshot['draft_version'] = (int) $raw['draft_version'];
        }
        return $snapshot;
    }

    private function assertMedia(?string $id, string $kind): void
    {
        if ($id === null) {
            return;
        }
        $media = $this->media->findAny($id);
        if ($media === null || ($media['media_type'] ?? null) !== $kind) {
            throw new HttpException(422, 'invalid_draft_media', 'Draft contains a missing media file or a media type mismatch.');
        }
    }
}
