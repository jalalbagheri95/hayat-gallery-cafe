<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Infrastructure;

use RuntimeException;
use ZipArchive;

final class BackupArchiveBuilder
{
    public function __construct(private readonly BackupFileCollector $files)
    {
    }

    /** @param array{table_count: int, row_count: int, database: array{engine: string, version: string, server_version: string, version_comment: string}} $databaseStats @return array{file_count: int, table_count: int, manifest: array<string, mixed>} */
    public function build(
        string $applicationRoot,
        string $databaseDirectory,
        string $targetZip,
        string $backupUuid,
        string $appVersion,
        int $schemaVersion,
        array $databaseStats,
        int $maxEntries,
        int $maxUncompressedBytes,
    ): array {
        if (!class_exists(ZipArchive::class)) throw new RuntimeException('The PHP ZIP extension is required for full backups.');
        $files = $this->files->collect($applicationRoot);
        $databaseFiles = $this->collectDatabaseFiles($databaseDirectory);
        $entryCount = count($files) + count($databaseFiles) + 1;
        $totalBytes = array_sum(array_column($files, 'size')) + array_sum(array_column($databaseFiles, 'size'));
        if ($entryCount > $maxEntries || $totalBytes > $maxUncompressedBytes) {
            throw new RuntimeException('The full backup exceeds the configured file count or uncompressed size limit.');
        }

        $manifest = [
            'format_version' => 1,
            'product' => 'hayat-gallery-cafe',
            'backup_uuid' => $backupUuid,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'app_version' => $appVersion,
            'schema_version' => $schemaVersion,
            'database' => $databaseStats['database'],
            'file_count' => count($files),
            'table_count' => $databaseStats['table_count'],
            'row_count' => $databaseStats['row_count'],
            'uncompressed_bytes' => $totalBytes,
            'files' => array_map(static fn (array $file): array => [
                'path' => $file['path'], 'size' => $file['size'], 'sha256' => $file['sha256'], 'mode' => $file['mode'],
            ], $files),
            'database_files' => $databaseFiles,
        ];

        $zip = new ZipArchive();
        if ($zip->open($targetZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the full backup archive.');
        }
        try {
            foreach ($files as $file) {
                if (!$zip->addFile($file['absolute_path'], 'files/' . $file['path'])) {
                    throw new RuntimeException('A site file could not be added to the backup archive.');
                }
            }
            foreach ($databaseFiles as $file) {
                $absolute = $databaseDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file['path']);
                if (!$zip->addFile($absolute, 'database/' . $file['path'])) {
                    throw new RuntimeException('A database snapshot file could not be added to the backup archive.');
                }
            }
            $manifestJson = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (!$zip->addFromString('manifest.json', $manifestJson)) {
                throw new RuntimeException('The backup manifest could not be added to the archive.');
            }
            $zip->setCompressionName('manifest.json', ZipArchive::CM_DEFLATE, 6);
            if (!$zip->close()) throw new RuntimeException('The full backup archive could not be finalized.');
        } catch (\Throwable $error) {
            $zip->close();
            @unlink($targetZip);
            throw $error;
        }

        return ['file_count' => count($files), 'table_count' => $databaseStats['table_count'], 'manifest' => $manifest];
    }

    /** @return list<array{path: string, size: int, sha256: string}> */
    private function collectDatabaseFiles(string $directory): array
    {
        $result = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || !$file->isFile()) throw new RuntimeException('The database snapshot contains an unsupported filesystem entry.');
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($directory, DIRECTORY_SEPARATOR)) + 1));
            if (!preg_match('~^(?:schema\.json|data/[A-Za-z0-9_]+\.jsonl)$~', $path)) {
                throw new RuntimeException('The database snapshot contains an unexpected file.');
            }
            $size = filesize($file->getPathname());
            $hash = hash_file('sha256', $file->getPathname());
            if (!is_int($size) || !is_string($hash)) throw new RuntimeException('A database snapshot file could not be verified.');
            $result[] = ['path' => $path, 'size' => $size, 'sha256' => $hash];
        }
        usort($result, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
        return $result;
    }
}
