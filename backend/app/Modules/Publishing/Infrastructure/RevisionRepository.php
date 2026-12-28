<?php

declare(strict_types=1);

namespace Hayat\Modules\Publishing\Infrastructure;

use PDO;

final class RevisionRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function create(
        string $versionLabel,
        string $summary,
        string $snapshotJson,
        string $snapshotSha256,
        int $draftVersion,
        int $schemaVersion,
        string $publishedBy,
        string $publishedAt,
    ): int {
        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO menu_revisions (
    version_label, summary, snapshot_json, snapshot_sha256, draft_version,
    schema_version, published_by, published_at
) VALUES (
    :version_label, :summary, :snapshot_json, :snapshot_sha256, :draft_version,
    :schema_version, :published_by, :published_at
)
SQL);
        $statement->execute([
            'version_label' => $versionLabel,
            'summary' => $summary,
            'snapshot_json' => $snapshotJson,
            'snapshot_sha256' => $snapshotSha256,
            'draft_version' => $draftVersion,
            'schema_version' => $schemaVersion,
            'published_by' => $publishedBy,
            'published_at' => $publishedAt,
        ]);
        return (int) $this->connection->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $statement = $this->connection->query(<<<'SQL'
SELECT r.id, r.version_label, r.summary, r.snapshot_sha256, r.draft_version,
       r.schema_version, r.published_by, r.published_at, u.display_name AS publisher_name
FROM menu_revisions r
LEFT JOIN admin_users u ON u.id = r.published_by
ORDER BY r.id DESC
LIMIT 100
SQL);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'version_label' => (string) $row['version_label'],
            'summary' => (string) $row['summary'],
            'snapshot_sha256' => (string) $row['snapshot_sha256'],
            'draft_version' => (int) $row['draft_version'],
            'schema_version' => (int) $row['schema_version'],
            'published_by' => (string) $row['published_by'],
            'publisher_name' => (string) ($row['publisher_name'] ?? ''),
            'published_at' => (string) $row['published_at'],
        ], $statement->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->connection->prepare(<<<'SQL'
SELECT r.id, r.version_label, r.summary, r.snapshot_json, r.snapshot_sha256,
       r.draft_version, r.schema_version, r.published_by, r.published_at,
       u.display_name AS publisher_name
FROM menu_revisions r
LEFT JOIN admin_users u ON u.id = r.published_by
WHERE r.id = :id
LIMIT 1
SQL);
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        if (!hash_equals((string) $row['snapshot_sha256'], hash('sha256', (string) $row['snapshot_json']))) {
            throw new \RuntimeException('Menu revision snapshot checksum does not match.');
        }
        $snapshot = json_decode((string) $row['snapshot_json'], true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot)) {
            throw new \RuntimeException('Revision snapshot is not a JSON object.');
        }
        return [
            'id' => (int) $row['id'],
            'version_label' => (string) $row['version_label'],
            'summary' => (string) $row['summary'],
            'snapshot_sha256' => (string) $row['snapshot_sha256'],
            'draft_version' => (int) $row['draft_version'],
            'schema_version' => (int) $row['schema_version'],
            'published_by' => (string) $row['published_by'],
            'publisher_name' => (string) ($row['publisher_name'] ?? ''),
            'published_at' => (string) $row['published_at'],
            'snapshot' => $snapshot,
        ];
    }
}
