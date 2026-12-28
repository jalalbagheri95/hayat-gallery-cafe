<?php

declare(strict_types=1);

namespace Hayat\Modules\Media\Infrastructure;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Media\Application\MediaFileInspector;

final class MediaStorage
{
    public function __construct(
        private readonly Config $config,
        private readonly MediaFileInspector $inspector,
    ) {
    }

    /** @param array<string, mixed> $upload @return array{record: array<string, mixed>, absolute_path: string} */
    public function store(array $upload, string $kind, string $adminId): array
    {
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $status = in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 422;
            throw new HttpException($status, 'upload_failed', $this->uploadErrorMessage($error));
        }

        $temporaryPath = $upload['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new HttpException(422, 'invalid_upload_origin', 'The file was not received through a valid HTTP upload.');
        }
        $inspection = $this->inspector->inspect($temporaryPath, $kind);

        $root = (string) $this->config->get('media.upload_root', '');
        if ($root === '' || !str_starts_with($root, DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('Media upload root must be an absolute filesystem path.');
        }
        if (is_link($root)) {
            throw new \RuntimeException('Media upload root cannot be a symbolic link.');
        }
        if (!is_dir($root) && !mkdir($root, 0755, true) && !is_dir($root)) {
            throw new \RuntimeException('Could not create the media upload directory.');
        }
        $rootReal = realpath($root);
        if (!is_string($rootReal) || !is_writable($rootReal)) {
            throw new \RuntimeException('Media upload directory is not writable.');
        }

        $folder = ['image' => 'images', 'video' => 'videos', 'font' => 'fonts'][$kind] ?? null;
        if ($folder === null) {
            throw new HttpException(422, 'unsupported_media_type', 'Media type must be image, video or font.');
        }
        $relativeDirectory = $folder . '/' . gmdate('Y/m');
        $targetDirectory = $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDirectory);
        if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0755, true) && !is_dir($targetDirectory)) {
            throw new \RuntimeException('Could not create the dated media directory.');
        }
        $targetReal = realpath($targetDirectory);
        if (!is_string($targetReal) || !str_starts_with($targetReal, $rootReal . DIRECTORY_SEPARATOR) || !is_writable($targetReal)) {
            throw new \RuntimeException('Media upload directory resolved outside the configured root.');
        }

        $id = Uuid::v4();
        $storedName = $id . '.' . $inspection['extension'];
        $destination = $targetReal . DIRECTORY_SEPARATOR . $storedName;
        if (file_exists($destination) || !move_uploaded_file($temporaryPath, $destination)) {
            throw new \RuntimeException('Could not safely move the uploaded media file.');
        }
        @chmod($destination, 0644);
        $checksum = hash_file('sha256', $destination);
        if (!is_string($checksum)) {
            @unlink($destination);
            throw new \RuntimeException('Could not calculate the uploaded file checksum.');
        }

        $relativePath = $relativeDirectory . '/' . $storedName;
        $publicBase = rtrim((string) $this->config->get('media.public_base_url', '/uploads'), '/');
        if (!str_starts_with($publicBase, '/') || str_starts_with($publicBase, '//') || str_contains($publicBase, '..')) {
            @unlink($destination);
            throw new \RuntimeException('Media public URL base is invalid.');
        }

        $originalName = str_replace('\\', '/', (string) ($upload['name'] ?? 'upload'));
        $originalName = basename($originalName);
        $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?? 'upload';
        $originalName = mb_substr(trim($originalName), 0, 255, 'UTF-8');
        if ($originalName === '') {
            $originalName = 'upload.' . $inspection['extension'];
        }

        return [
            'absolute_path' => $destination,
            'record' => [
                'id' => $id,
                'original_name' => $originalName,
                'stored_name' => $storedName,
                'relative_path' => $relativePath,
                'public_url' => $publicBase . '/' . $relativePath,
                'media_type' => $kind,
                'mime_type' => $inspection['mime_type'],
                'extension' => $inspection['extension'],
                'file_size' => $inspection['file_size'],
                'sha256' => $checksum,
                'width' => $inspection['width'],
                'height' => $inspection['height'],
                'uploaded_by' => $adminId,
            ],
        ];
    }

    private function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the server upload limit.',
            UPLOAD_ERR_PARTIAL => 'The uploaded file was only partially received.',
            UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload temporary directory is missing.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file.',
            UPLOAD_ERR_EXTENSION => 'A server extension stopped the upload.',
            default => 'The upload failed for an unknown reason.',
        };
    }
}
