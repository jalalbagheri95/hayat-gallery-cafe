<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Application;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;
use ZipArchive;

final class UpdateArchiveValidator
{
    /** @var array<string, true> */
    private const REQUIRED_FILES = [
        'index.html' => true,
        'api/index.php' => true,
        'app/bootstrap.php' => true,
        'config/release-public.pem' => true,
    ];

    public function __construct(private readonly Config $config)
    {
    }

    /** @return array{entries: int, uncompressed_bytes: int} */
    public function validate(string $archivePath): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new HttpException(503, 'zip_extension_missing', 'The PHP ZIP extension is required to stage updates.');
        }

        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new HttpException(422, 'update_archive_invalid', 'The update archive is not a valid, consistent ZIP file.');
        }

        $count = $zip->numFiles;
        $maxEntries = (int) $this->config->get('updater.max_archive_entries', 5000);
        $maxUncompressed = (int) $this->config->get('updater.max_archive_uncompressed_bytes', 536870912);
        if ($count < count(self::REQUIRED_FILES) || $count > $maxEntries) {
            $zip->close();
            throw new HttpException(422, 'update_archive_invalid', 'The update archive has an invalid number of entries.');
        }

        $seen = [];
        $required = self::REQUIRED_FILES;
        $totalSize = 0;

        for ($index = 0; $index < $count; $index++) {
            $name = $zip->getNameIndex($index);
            $stat = $zip->statIndex($index);
            if (!is_string($name) || !is_array($stat) || $name === '' || str_contains($name, "\0")) {
                $zip->close();
                throw new HttpException(422, 'update_archive_invalid', 'The update archive contains an invalid entry.');
            }

            $normalized = str_replace('\\', '/', $name);
            $isDirectory = str_ends_with($normalized, '/');
            $path = $isDirectory ? substr($normalized, 0, -1) : $normalized;
            $segments = explode('/', $path);
            $hasLongSegment = false;
            $hasHiddenSegment = false;
            foreach ($segments as $segment) {
                if (strlen($segment) > 255) {
                    $hasLongSegment = true;
                }
                if (str_starts_with($segment, '.') && !(!$isDirectory && $path === 'app/.htaccess' && $segment === '.htaccess')) {
                    $hasHiddenSegment = true;
                }
            }
            if ($path === '' || strlen($path) > 1024 || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)
                || $hasLongSegment
                || $hasHiddenSegment
                || in_array('..', $segments, true)
                || in_array('.', $segments, true)
                || in_array('', $segments, true)
                || isset($seen[strtolower($path)])
            ) {
                $zip->close();
                throw new HttpException(422, 'update_archive_path_invalid', 'The update archive contains a duplicate or unsafe path.');
            }
            $seen[strtolower($path)] = true;

            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                $fileType = ($attributes >> 16) & 0170000;
                $expectedType = $isDirectory ? 0040000 : 0100000;
                if ($fileType !== 0 && $fileType !== $expectedType) {
                    $zip->close();
                    throw new HttpException(422, 'update_archive_link_invalid', 'The update archive must contain regular files and directories only.');
                }
            }

            if ($isDirectory) {
                if (!$this->isAllowedDirectory($path)) {
                    $zip->close();
                    throw new HttpException(422, 'update_archive_path_not_allowed', 'The update archive contains a directory outside the update allowlist.');
                }
                continue;
            }

            if (!$this->isAllowedFile($path)) {
                $zip->close();
                throw new HttpException(422, 'update_archive_path_not_allowed', 'The update archive contains a file outside the update allowlist.');
            }

            if (method_exists($zip, 'getEncryptionMethodIndex') && $zip->getEncryptionMethodIndex($index) !== ZipArchive::EM_NONE) {
                $zip->close();
                throw new HttpException(422, 'update_archive_encrypted_entry', 'Encrypted ZIP entries are not supported.');
            }

            $size = (int) ($stat['size'] ?? -1);
            if ($size < 0 || $size > $maxUncompressed - $totalSize) {
                $zip->close();
                throw new HttpException(413, 'update_archive_uncompressed_too_large', 'The expanded update archive exceeds the configured size limit.');
            }
            $totalSize += $size;

            if (isset($required[$path])) {
                if ($size < 1) {
                    $zip->close();
                    throw new HttpException(422, 'update_archive_incomplete', 'A required application file is empty.');
                }
                unset($required[$path]);
            }
        }

        $zip->close();
        if ($required !== []) {
            throw new HttpException(422, 'update_archive_incomplete', 'The update archive is missing required application files.');
        }

        return ['entries' => $count, 'uncompressed_bytes' => $totalSize];
    }

    private function isAllowedDirectory(string $path): bool
    {
        return in_array($path, ['assets', 'brand', 'fonts', 'api', 'app', 'app/Core', 'app/Modules', 'config', 'database', 'database/migrations'], true)
            || preg_match('~^(?:assets|brand|fonts|app|database/migrations)(?:/[A-Za-z0-9._-]+)*$~', $path) === 1;
    }

    private function isAllowedFile(string $path): bool
    {
        if ($path === 'release-manifest.json') return true;
        return preg_match('~^(?:index\.html|assets/[A-Za-z0-9_-][A-Za-z0-9._/-]*\.(?:js|css|map|woff2?|ttf|otf|svg|png|jpe?g|webp|avif|mp4|webm)|brand/[A-Za-z0-9_-][A-Za-z0-9._/-]*\.(?:svg|png|jpe?g|webp|avif|mp4|webm)|fonts/(?:README\.md|licenses/[A-Za-z0-9_-][A-Za-z0-9._-]*\.txt|[A-Za-z0-9_-][A-Za-z0-9._/-]*\.(?:woff2?|ttf|otf))|api/index\.php|app/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9._-]+\.php|app/\.htaccess|database/migrations/\d{14}_[a-z0-9_]+\.php|config/(?:application\.example\.php|release-public\.pem))$~', $path) === 1;
    }
}
