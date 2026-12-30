<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Application;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\MigrationRunner;
use PDO;
use RuntimeException;
use ZipArchive;

final class UpdateArchiveInstaller
{
    public function __construct(private readonly Config $config, private readonly PDO $connection)
    {
    }

    /** @return list<string> */
    public function install(string $archivePath, array $manifest): array
    {
        (new UpdateArchiveValidator($this->config))->validate($archivePath);
        $configuredRoot = $this->config->requireString('paths.app_root');
        $appRoot = realpath($configuredRoot);
        $temporaryRoot = $this->config->requireString('backup.temporary_root');
        if (is_link($configuredRoot) || !is_string($appRoot) || !is_dir($appRoot)) throw new RuntimeException('The application root directory is unavailable.');
        if (!is_dir($temporaryRoot) && !mkdir($temporaryRoot, 0700, true) && !is_dir($temporaryRoot)) {
            throw new RuntimeException('The update staging directory could not be created.');
        }
        $stage = rtrim($temporaryRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'update-' . bin2hex(random_bytes(8));
        if (!mkdir($stage, 0700, true)) throw new RuntimeException('The update staging directory could not be created.');

        try {
            $zip = new ZipArchive();
            if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true || !$zip->extractTo($stage)) {
                throw new RuntimeException('The validated update package could not be extracted.');
            }
            $zip->close();

            $installedFiles = [];
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($iterator as $file) {
                if ($file->isLink() || !$file->isFile()) throw new RuntimeException('The extracted update contains an unsupported filesystem entry.');
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($stage) + 1));
                if ($relative === 'release-manifest.json') continue; // Metadata is validated before installation and is never deployed.
                if (!$this->isAllowedPath($relative)) throw new RuntimeException('The extracted update contains a file outside the installation allowlist.');
                $destination = $appRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $this->replaceAtomically($file->getPathname(), $destination, $appRoot, $relative);
                $installedFiles[] = $relative;
            }

            sort($installedFiles, SORT_STRING);
            $migrationDirectory = $appRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
            (new MigrationRunner($this->connection, $migrationDirectory))->migrate();

            $state = $this->connection->query('SELECT app_version, schema_version FROM system_state WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
            if (!is_array($state) || (int) $state['schema_version'] !== (int) $manifest['schema_target']) {
                throw new RuntimeException('The installed database schema does not match the release manifest target.');
            }
            return $installedFiles;
        } finally {
            $this->removeDirectory($stage);
        }
    }

    private function isAllowedPath(string $path): bool
    {
        if ($path === 'index.html' || $path === 'api/index.php'
            || preg_match('~^(?:assets|brand|fonts)/[A-Za-z0-9._/-]+$~', $path)
            || preg_match('~^app/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+$~', $path)
            || preg_match('~^database/migrations/\d{14}_[a-z0-9_]+\.php$~', $path)
            || in_array($path, ['config/application.example.php', 'config/release-public.pem'], true)
        ) return true;
        return false;
    }

    private function replaceAtomically(string $source, string $destination, string $appRoot, string $relative): void
    {
        if (is_link($appRoot) || $relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\')
            || str_contains($relative, ':') || in_array('..', explode('/', $relative), true)
        ) {
            throw new RuntimeException('An update destination path is invalid.');
        }
        $segments = explode('/', $relative);
        array_pop($segments);
        $directory = $appRoot;
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') throw new RuntimeException('An update destination contains an invalid path segment.');
            $directory .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($directory) || (file_exists($directory) && !is_dir($directory))) {
                throw new RuntimeException('An update destination directory is a symbolic link or a non-directory file.');
            }
            if (!is_dir($directory) && !mkdir($directory, 0750) && !is_dir($directory)) {
                throw new RuntimeException('An application directory could not be created during update.');
            }
            $realDirectory = realpath($directory);
            if (!is_string($realDirectory) || !str_starts_with($realDirectory, $appRoot . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('An update destination resolved outside the application root.');
            }
        }
        if (is_link($destination) || (file_exists($destination) && !is_file($destination))) {
            throw new RuntimeException('An update target is a symbolic link or a non-file.');
        }
        $temporary = $destination . '.update-' . bin2hex(random_bytes(6));
        if (!copy($source, $temporary)) throw new RuntimeException('An application file could not be staged for update.');
        $mode = is_file($destination) ? (fileperms($destination) & 0755) : 0644;
        if (!chmod($temporary, $mode) || !rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('An application file could not be atomically replaced.');
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path) || is_link($path)) return;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) @rmdir($entry->getPathname());
            else @unlink($entry->getPathname());
        }
        @rmdir($path);
    }
}
