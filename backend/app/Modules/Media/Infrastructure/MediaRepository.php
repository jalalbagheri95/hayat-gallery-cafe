<?php

declare(strict_types=1);

namespace Hayat\Modules\Media\Infrastructure;

use Hayat\Core\Http\HttpException;
use PDO;

final class MediaRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /** @param array<string, mixed> $media @return array<string, mixed> */
    public function create(array $media): array
    {
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO media_files (
    id, original_name, stored_name, relative_path, public_url, media_type, mime_type,
    extension, file_size, sha256, width, height, uploaded_by, created_at
) VALUES (
    :id, :original_name, :stored_name, :relative_path, :public_url, :media_type, :mime_type,
    :extension, :file_size, :sha256, :width, :height, :uploaded_by, UTC_TIMESTAMP(6)
)
SQL);
        $statement->execute($media);
        return $this->findActive((string) $media['id']) ?? throw new \RuntimeException('Uploaded media metadata could not be read.');
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $kind = null): array
    {
        if ($kind !== null) {
            $statement = $this->connection->prepare('SELECT * FROM media_files WHERE deleted_at IS NULL AND media_type = :kind ORDER BY created_at DESC LIMIT 500');
            $statement->execute(['kind' => $kind]);
        } else {
            $statement = $this->connection->query('SELECT * FROM media_files WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 500');
        }
        return array_map([$this, 'map'], $statement->fetchAll());
    }

    public function delete(string $id): void
    {
        $find = $this->connection->prepare('SELECT id FROM media_files WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $find->execute(['id' => $id]);
        if ($find->fetchColumn() === false) {
            throw new HttpException(404, 'media_not_found', 'Media file was not found.');
        }

        $referenceChecks = [
            'SELECT 1 FROM menu_categories WHERE image_media_id = :id LIMIT 1',
            'SELECT 1 FROM menu_products WHERE image_media_id = :id LIMIT 1',
            'SELECT 1 FROM menu_settings WHERE logo_media_id = :id1 OR hero_image_media_id = :id2 OR hero_video_media_id = :id3 OR gallery_image_1_media_id = :id4 OR gallery_image_2_media_id = :id5 LIMIT 1',
        ];
        foreach ($referenceChecks as $index => $sql) {
            $check = $this->connection->prepare($sql);
            $parameters = $index === 2
                ? ['id1' => $id, 'id2' => $id, 'id3' => $id, 'id4' => $id, 'id5' => $id]
                : ['id' => $id];
            $check->execute($parameters);
            if ($check->fetchColumn() !== false) {
                throw new HttpException(409, 'media_in_use', 'Remove this media from Draft settings and content before deleting it.');
            }
        }

        // Files are soft-deleted only. Keeping bytes prevents a previously published
        // snapshot or a historical revision from losing its media URL.
        $statement = $this->connection->prepare('UPDATE media_files SET deleted_at = UTC_TIMESTAMP(6) WHERE id = :id AND deleted_at IS NULL');
        $statement->execute(['id' => $id]);
    }

    /** @return array<string, mixed>|null */
    public function findActive(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM media_files WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $this->map($row) : null;
    }

    /** @return array<string, mixed>|null Includes soft-deleted rows for revision restoration. */
    public function findAny(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM media_files WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $this->map($row) : null;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function map(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'original_name' => (string) $row['original_name'],
            'public_url' => (string) $row['public_url'],
            'media_type' => (string) $row['media_type'],
            'mime_type' => (string) $row['mime_type'],
            'extension' => (string) $row['extension'],
            'file_size' => (int) $row['file_size'],
            'sha256' => (string) $row['sha256'],
            'width' => $row['width'] === null ? null : (int) $row['width'],
            'height' => $row['height'] === null ? null : (int) $row['height'],
            'created_at' => (string) $row['created_at'],
        ];
    }
}
