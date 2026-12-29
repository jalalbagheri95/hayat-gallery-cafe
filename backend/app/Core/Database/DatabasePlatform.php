<?php

declare(strict_types=1);

namespace Hayat\Core\Database;

use PDO;
use RuntimeException;

final class DatabasePlatform
{
    private function __construct(
        public readonly string $engine,
        public readonly string $version,
        public readonly string $serverVersion,
        public readonly string $versionComment,
    ) {
    }

    public static function detect(PDO $connection): self
    {
        $row = $connection->query('SELECT VERSION() AS server_version, @@version_comment AS version_comment')
            ->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('The database server did not return its platform information.');
        }

        return self::fromServerInfo((string) ($row['server_version'] ?? ''), (string) ($row['version_comment'] ?? ''));
    }

    public static function fromServerInfo(string $serverVersion, string $versionComment): self
    {
        $serverVersion = trim($serverVersion);
        $versionComment = trim($versionComment);
        $identity = strtolower($serverVersion . ' ' . $versionComment);

        if (str_contains($identity, 'mariadb')) {
            $engine = 'mariadb';
            // MariaDB may prepend 5.5.5- for MySQL client compatibility.
            $normalized = preg_replace('/^5\.5\.5-/', '', $serverVersion) ?? $serverVersion;
        } elseif (str_contains($identity, 'mysql')) {
            $engine = 'mysql';
            $normalized = $serverVersion;
        } else {
            throw new RuntimeException('The database server engine is not supported. Use MariaDB 10.6+ or MySQL 8.0.16+.');
        }

        if (!preg_match('/^(\d+\.\d+\.\d+)/', $normalized, $match)) {
            throw new RuntimeException('The database server returned an unrecognized version string.');
        }

        return new self($engine, $match[1], $serverVersion, $versionComment);
    }

    /** @return array{engine: string, version: string, server_version: string, version_comment: string} */
    public function toArray(): array
    {
        return [
            'engine' => $this->engine,
            'version' => $this->version,
            'server_version' => $this->serverVersion,
            'version_comment' => $this->versionComment,
        ];
    }
}
