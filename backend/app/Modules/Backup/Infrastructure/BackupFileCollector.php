<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Infrastructure;

use FilesystemIterator;
use RuntimeException;

final class BackupFileCollector
{
    /** @return list<array{path: string, absolute_path: string, size: int, sha256: string, mode: int}> */
    public function collect(string $root): array
    {
        $rootReal = realpath($root);
        if (!is_string($rootReal) || !is_dir($rootReal) || is_link($root)) {
            throw new RuntimeException('The application root directory is not available for backup.');
        }
        $files = [];
        $this->walk($rootReal, '', $rootReal, $files);
        usort($files, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
        return $files;
    }

    /** @param list<array{path: string, absolute_path: string, size: int, sha256: string, mode: int}> $files */
    private function walk(string $directory, string $relativeDirectory, string $root, array &$files): void
    {
        $iterator = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $entry) {
            $name = $entry->getFilename();
            $relative = $relativeDirectory === '' ? $name : $relativeDirectory . '/' . $name;
            if ($this->isExcluded($relative)) continue;
            if ($entry->isLink()) {
                throw new RuntimeException('The application contains a symbolic link outside the full-backup policy: ' . $relative);
            }
            $path = $entry->getPathname();
            if ($entry->isDir()) {
                if (!$this->isAllowedDirectory($relative)) {
                    throw new RuntimeException('The application contains a directory outside the full-backup allowlist: ' . $relative);
                }
                $this->walk($path, $relative, $root, $files);
                continue;
            }
            if (!$entry->isFile()) continue;
            if (!$this->isAllowedFile($relative)) {
                throw new RuntimeException('The application contains a file outside the full-backup allowlist: ' . $relative);
            }
            $real = realpath($path);
            if (!is_string($real) || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('A backup file resolved outside the application root.');
            }
            $size = filesize($real);
            $hash = hash_file('sha256', $real);
            $permissions = fileperms($real);
            if (!is_int($size) || !is_string($hash) || !is_int($permissions)) {
                throw new RuntimeException('A file could not be inspected while creating the backup.');
            }
            $files[] = [
                'path' => str_replace('\\', '/', $relative),
                'absolute_path' => $real,
                'size' => $size,
                'sha256' => $hash,
                'mode' => $permissions & 0777,
            ];
        }
    }

    private function isExcluded(string $relative): bool
    {
        $path = str_replace('\\', '/', $relative);
        $first = explode('/', $path, 2)[0];
        if (in_array($first, ['.git', 'node_modules', 'docs', 'release-output', '.local-secrets', '.github', '.well-known', 'cgi-bin', 'backend', 'scripts', 'tests', 'supabase', 'design-preview', 'dist'], true)) return true;
        if (in_array($path, [
            '.gitattributes', '.gitignore', '.user.ini', 'php.ini', 'README.md', 'README.fa.md', 'package.json', 'package-lock.json',
            'tsconfig.json', 'vite.config.ts', 'index.tsx', 'index.css', 'error_log', '.DS_Store', 'Thumbs.db',
            'config/local.php', 'config/backup-key.php', 'config/release-private.pem',
        ], true) || preg_match('~(?:^|/)\.env(?:\..*)?$~', $path) === 1) return true;
        foreach ([
            'storage',
        ] as $excluded) {
            if ($path === $excluded || str_starts_with($path, $excluded . '/')) return true;
        }
        return false;
    }

    private function isAllowedDirectory(string $path): bool
    {
        if (in_array($path, ['assets', 'brand', 'fonts', 'api', 'app', 'bin', 'config', 'database', 'install', 'uploads'], true)) return true;
        if (preg_match('~^(?:assets|brand|fonts|app)/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$~', $path) === 1) return true;
        if (preg_match('~^fonts/licenses$~', $path) === 1) return true;
        if (preg_match('~^database/migrations$~', $path) === 1) return true;
        if (preg_match('~^uploads/(?:images|videos|fonts|documents)(?:/[0-9]{4}(?:/(?:0[1-9]|1[0-2]))?)?$~', $path) === 1) return true;
        return false;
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
}
