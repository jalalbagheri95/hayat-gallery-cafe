<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !class_exists(ZipArchive::class) || $argc !== 3) {
    fwrite(STDERR, "Usage: php create-zip.php <source-directory> <archive-path>\n");
    exit(2);
}

$source = realpath($argv[1]);
$archivePath = $argv[2];
if (!is_string($source) || !is_dir($source)) {
    throw new RuntimeException('The release staging directory does not exist.');
}

$zip = new ZipArchive();
$opened = $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
if ($opened !== true) {
    throw new RuntimeException('The release archive could not be created.');
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY,
);
foreach ($iterator as $file) {
    if (!$file instanceof SplFileInfo || $file->isLink()) {
        $zip->close();
        @unlink($archivePath);
        throw new RuntimeException('Release packages must not contain symbolic links.');
    }
    if (!$file->isFile()) {
        continue;
    }
    $path = $file->getRealPath();
    if (!is_string($path) || !str_starts_with($path, $source . DIRECTORY_SEPARATOR)) {
        $zip->close();
        @unlink($archivePath);
        throw new RuntimeException('A release file resolves outside the staging directory.');
    }
    $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($source) + 1));
    if (!$zip->addFile($path, $relative)) {
        $zip->close();
        @unlink($archivePath);
        throw new RuntimeException('A release file could not be added to the archive.');
    }
}

if (!$zip->close()) {
    @unlink($archivePath);
    throw new RuntimeException('The release archive could not be finalized.');
}
