<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Application;

use Hayat\Core\Config\Config;
use RuntimeException;
use ZipArchive;

final class BackupArchiveValidator
{
    public function __construct(private readonly Config $config)
    {
    }

    /** @return array<string, mixed> */
    public function validate(string $archivePath): array
    {
        if (!class_exists(ZipArchive::class) || !is_file($archivePath) || is_link($archivePath)) {
            throw new RuntimeException('The decrypted backup archive is not available.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('The backup archive is not a valid ZIP file.');
        }

        try {
            $maxEntries = (int) $this->config->get('backup.max_entries', 20000);
            $maxBytes = (int) $this->config->get('backup.max_uncompressed_bytes', 1073741824);
            if ($zip->numFiles < 2 || $zip->numFiles > $maxEntries) {
                throw new RuntimeException('The backup archive contains an invalid number of entries.');
            }

            $entries = [];
            $caseFoldedPaths = [];
            $totalBytes = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                $stat = $zip->statIndex($index);
                if (!is_string($name) || !is_array($stat) || str_contains($name, "\0") || str_contains($name, '\\')
                    || str_starts_with($name, '/') || str_ends_with($name, '/') || in_array('..', explode('/', $name), true)
                ) {
                    throw new RuntimeException('The backup archive contains an unsafe path.');
                }
                $opsys = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                    $fileType = ($attributes >> 16) & 0170000;
                    if ($fileType !== 0 && $fileType !== 0100000) {
                        throw new RuntimeException('The backup archive must not contain links or special files.');
                    }
                }
                if (method_exists($zip, 'getEncryptionMethodIndex') && $zip->getEncryptionMethodIndex($index) !== ZipArchive::EM_NONE) {
                    throw new RuntimeException('Encrypted ZIP entries are not supported inside an HPB backup.');
                }
                if (isset($caseFoldedPaths[strtolower($name)])) throw new RuntimeException('The backup archive contains duplicate paths.');
                $caseFoldedPaths[strtolower($name)] = true;
                if (!$this->isAllowedPath($name)) throw new RuntimeException('The backup archive contains a file outside its allowlist.');
                $size = (int) ($stat['size'] ?? -1);
                if ($size < 0 || ($totalBytes += $size) > $maxBytes) throw new RuntimeException('The backup archive exceeds the configured uncompressed size limit.');
                $entries[$name] = ['size' => $size, 'index' => $index];
            }

            if (!isset($entries['manifest.json'])) throw new RuntimeException('The backup manifest is missing.');
            $manifestStream = $zip->getStream('manifest.json');
            if ($manifestStream === false) throw new RuntimeException('The backup manifest could not be read.');
            $manifestRaw = stream_get_contents($manifestStream, 16 * 1024 * 1024 + 1);
            fclose($manifestStream);
            if (!is_string($manifestRaw) || strlen($manifestRaw) > 16 * 1024 * 1024) throw new RuntimeException('The backup manifest is too large.');
            try {
                $manifest = json_decode($manifestRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new RuntimeException('The backup manifest is invalid JSON.');
            }
            if (!is_array($manifest) || ($manifest['format_version'] ?? null) !== 1
                || ($manifest['product'] ?? null) !== 'hayat-gallery-cafe'
                || !is_string($manifest['backup_uuid'] ?? null)
                || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $manifest['backup_uuid'])
                || !is_string($manifest['created_at'] ?? null)
                || !is_array($manifest['files'] ?? null) || !array_is_list($manifest['files'])
                || !is_array($manifest['database_files'] ?? null) || !array_is_list($manifest['database_files'])
                || !is_int($manifest['file_count'] ?? null) || $manifest['file_count'] < 1
                || !is_int($manifest['table_count'] ?? null) || $manifest['table_count'] < 1
                || !is_int($manifest['row_count'] ?? null) || $manifest['row_count'] < 0
                || !is_int($manifest['uncompressed_bytes'] ?? null) || $manifest['uncompressed_bytes'] < 1
                || !is_int($manifest['schema_version'] ?? null) || $manifest['schema_version'] < 8
                || !is_string($manifest['app_version'] ?? null)
                || !preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $manifest['app_version'])
                || (isset($manifest['database']) && (!is_array($manifest['database'])
                    || !in_array($manifest['database']['engine'] ?? null, ['mariadb', 'mysql'], true)
                    || !is_string($manifest['database']['version'] ?? null)
                    || !preg_match('/^\d+\.\d+\.\d+$/', $manifest['database']['version'])
                    || !is_string($manifest['database']['server_version'] ?? null)
                    || !is_string($manifest['database']['version_comment'] ?? null)))
            ) {
                throw new RuntimeException('The backup manifest is missing required metadata.');
            }

            $expected = ['manifest.json' => true];
            $manifestBytes = 0;
            foreach ($manifest['files'] as $file) {
                if (!is_array($file) || !is_string($file['path'] ?? null) || !is_int($file['size'] ?? null)
                    || !is_string($file['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/i', $file['sha256'])
                    || !is_int($file['mode'] ?? null) || $file['mode'] < 0 || $file['mode'] > 0777
                ) {
                    throw new RuntimeException('The backup manifest contains invalid file metadata.');
                }
                $this->assertRelativePath($file['path']);
                if (!$this->isAllowedFile($file['path'])) throw new RuntimeException('The backup manifest contains a file outside its allowlist.');
                $archiveName = 'files/' . $file['path'];
                $this->verifyEntry($zip, $entries, $expected, $archiveName, $file['size'], $file['sha256']);
                $manifestBytes += $file['size'];
            }
            if (count($manifest['files']) !== $manifest['file_count']) throw new RuntimeException('The backup file count does not match its manifest.');

            $hasSchema = false;
            foreach ($manifest['database_files'] as $file) {
                if (!is_array($file) || !is_string($file['path'] ?? null) || !is_int($file['size'] ?? null)
                    || !is_string($file['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/i', $file['sha256'])
                ) {
                    throw new RuntimeException('The backup manifest contains invalid database file metadata.');
                }
                if ($file['path'] === 'schema.json') $hasSchema = true;
                if ($file['path'] !== 'schema.json' && !preg_match('~^data/[A-Za-z0-9_]+\.jsonl$~', $file['path'])) {
                    throw new RuntimeException('The backup contains an unsupported database snapshot path.');
                }
                $this->verifyEntry($zip, $entries, $expected, 'database/' . $file['path'], $file['size'], $file['sha256']);
                $manifestBytes += $file['size'];
            }
            if (!$hasSchema || count($manifest['database_files']) !== $manifest['table_count'] + 1) {
                throw new RuntimeException('The database schema or one or more table snapshots are missing.');
            }
            if ($manifestBytes !== $manifest['uncompressed_bytes']) throw new RuntimeException('The backup expanded size does not match its manifest.');

            if (count($expected) !== count($entries)) throw new RuntimeException('The backup archive contains unreferenced files.');
            $requiredFiles = [
                '.htaccess', 'index.html', 'api/index.php', 'api/.htaccess', 'app/bootstrap.php', 'app/.htaccess',
                'bin/migrate.php', 'bin/create-admin.php', 'bin/create-backup-key.php', 'bin/.htaccess',
                'config/.htaccess', 'config/application.example.php', 'config/release-public.pem',
                'database/.htaccess', 'uploads/.htaccess',
            ];
            foreach ($requiredFiles as $requiredFile) {
                if (!isset($expected['files/' . $requiredFile])) throw new RuntimeException('The backup is missing a required application file.');
            }
            $hasAsset = false;
            $hasMigration = false;
            foreach (array_keys($expected) as $path) {
                if (str_starts_with($path, 'files/assets/')) $hasAsset = true;
                if (preg_match('~^files/database/migrations/[0-9]{14}_[a-z0-9_]+\.php$~', $path)) $hasMigration = true;
            }
            if (!$hasAsset || !$hasMigration) throw new RuntimeException('The backup is missing application assets or database migrations.');
            return $manifest;
        } finally {
            $zip->close();
        }
    }

    /** @param array<string, array{size: int, index: int}> $entries @param array<string, bool> $expected */
    private function verifyEntry(ZipArchive $zip, array $entries, array &$expected, string $name, int $expectedSize, string $expectedHash): void
    {
        if (!isset($entries[$name]) || $entries[$name]['size'] !== $expectedSize) {
            throw new RuntimeException('A backup file is missing or has an invalid size.');
        }
        $stream = $zip->getStream($name);
        if ($stream === false) throw new RuntimeException('A backup file could not be read.');
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) throw new RuntimeException('A backup file could not be verified.');
                if ($chunk === '') {
                    if (feof($stream)) break;
                    throw new RuntimeException('A backup file read stalled.');
                }
                $bytes += strlen($chunk);
                hash_update($hash, $chunk);
            }
        } finally {
            fclose($stream);
        }
        if ($bytes !== $expectedSize || !hash_equals(strtolower($expectedHash), hash_final($hash))) {
            throw new RuntimeException('A backup file failed its SHA-256 verification.');
        }
        $expected[$name] = true;
    }

    private function isAllowedPath(string $path): bool
    {
        if ($path === 'manifest.json' || $path === 'database/schema.json' || preg_match('~^database/data/[A-Za-z0-9_]+\.jsonl$~', $path)) return true;
        if (!str_starts_with($path, 'files/')) return false;
        $relative = substr($path, 6);
        $this->assertRelativePath($relative);
        return $this->isAllowedFile($relative);
    }

    private function isAllowedFile(string $path): bool
    {
        if (in_array($path, [
            '.htaccess', 'index.html', 'README-INSTALL.txt', 'install/.htaccess', 'install/index.php', 'api/.htaccess', 'api/index.php',
            'app/.htaccess', 'bin/.htaccess', 'config/.htaccess', 'config/application.example.php',
            'config/release-public.pem', 'database/.htaccess', 'uploads/.htaccess',
        ], true)) return true;
        if (preg_match('~^app/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9._-]+\.php$~', $path) === 1) return true;
        if (preg_match('~^bin/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9._-]+\.php$~', $path) === 1) return true;
        if (preg_match('~^database/migrations/[0-9]{14}_[a-z0-9_]+\.php$~', $path) === 1) return true;
        if (preg_match('~^assets/[A-Za-z0-9_-][A-Za-z0-9._/-]*\.(?:js|css|map|woff2?|ttf|otf|svg|png|jpe?g|webp|avif|mp4|webm)$~i', $path) === 1) return true;
        if (preg_match('~^brand/[A-Za-z0-9_-][A-Za-z0-9._/-]*\.(?:svg|png|jpe?g|webp|avif|mp4|webm)$~i', $path) === 1) return true;
        if (preg_match('~^fonts/(?:README\.md|licenses/[A-Za-z0-9_-][A-Za-z0-9._-]*\.txt|[A-Za-z0-9_-][A-Za-z0-9._/-]*\.(?:woff2?|ttf|otf))$~i', $path) === 1) return true;
        return preg_match('~^uploads/(?:images/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9-]{36}\.(?:jpe?g|png|webp|avif)|videos/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9-]{36}\.(?:mp4|webm)|fonts/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9-]{36}\.(?:woff2?|ttf|otf)|documents/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9-]{36}\.pdf)$~i', $path) === 1;
    }

    private function assertRelativePath(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")
            || strlen($path) > 1024 || in_array('..', explode('/', $path), true) || in_array('.', explode('/', $path), true)
            || preg_match('/^[A-Za-z]:/', $path) || str_contains($path, ':')
        ) {
            throw new RuntimeException('The backup manifest contains an unsafe file path.');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || strlen($segment) > 255) throw new RuntimeException('The backup manifest contains an invalid path segment.');
        }
    }
}
