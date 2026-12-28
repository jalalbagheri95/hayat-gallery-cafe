<?php

declare(strict_types=1);

namespace Hayat\Modules\Media\Application;

use Hayat\Core\Http\HttpException;

final class MediaFileInspector
{
    private const LIMITS = ['image' => 5_242_880, 'video' => 52_428_800, 'font' => 2_097_152];

    /** @return array{mime_type: string, extension: string, file_size: int, width: int|null, height: int|null} */
    public function inspect(string $path, string $kind): array
    {
        if (!isset(self::LIMITS[$kind])) {
            throw new HttpException(422, 'unsupported_media_type', 'Media type must be image, video or font.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new HttpException(422, 'invalid_upload', 'Uploaded file could not be read.');
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > self::LIMITS[$kind]) {
            throw new HttpException(413, 'media_size_limit', sprintf('The %s file exceeds its size limit.', $kind));
        }
        if (!class_exists(\finfo::class)) {
            throw new \RuntimeException('The PHP fileinfo extension is required for media uploads.');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($path);
        if (!is_string($detectedMime)) {
            throw new HttpException(422, 'invalid_upload_mime', 'Could not detect the uploaded file type.');
        }

        $width = null;
        $height = null;
        if ($kind === 'image') {
            $image = @getimagesize($path);
            if (!is_array($image) || !isset($image['mime'], $image[0], $image[1])) {
                throw new HttpException(422, 'invalid_image', 'The uploaded file is not a valid supported image.');
            }
            $mime = (string) $image['mime'];
            $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/avif' => 'avif'];
            if (!isset($extensions[$mime]) || ($detectedMime !== $mime && $detectedMime !== 'application/octet-stream')) {
                throw new HttpException(422, 'unsupported_image_format', 'Only JPEG, PNG, WebP and AVIF images are accepted.');
            }
            $width = (int) $image[0];
            $height = (int) $image[1];
            if ($width < 1 || $height < 1 || ($width * $height) > 40_000_000) {
                throw new HttpException(422, 'image_dimensions_limit', 'Image dimensions exceed the supported limit.');
            }
            return ['mime_type' => $mime, 'extension' => $extensions[$mime], 'file_size' => $size, 'width' => $width, 'height' => $height];
        }

        $header = file_get_contents($path, false, null, 0, 16);
        if (!is_string($header)) {
            throw new HttpException(422, 'invalid_upload', 'Could not inspect the uploaded file signature.');
        }

        if ($kind === 'video') {
            if (strlen($header) >= 8 && substr($header, 4, 4) === 'ftyp' && in_array($detectedMime, ['video/mp4', 'application/octet-stream'], true)) {
                return ['mime_type' => 'video/mp4', 'extension' => 'mp4', 'file_size' => $size, 'width' => null, 'height' => null];
            }
            if (str_starts_with($header, "\x1A\x45\xDF\xA3") && in_array($detectedMime, ['video/webm', 'application/octet-stream'], true)) {
                return ['mime_type' => 'video/webm', 'extension' => 'webm', 'file_size' => $size, 'width' => null, 'height' => null];
            }
            throw new HttpException(422, 'unsupported_video_format', 'Only valid MP4 and WebM video files are accepted.');
        }

        $fontFormats = [
            'wOF2' => ['font/woff2', 'woff2'],
            'wOFF' => ['font/woff', 'woff'],
            'OTTO' => ['font/otf', 'otf'],
            'true' => ['font/ttf', 'ttf'],
            'typ1' => ['font/ttf', 'ttf'],
        ];
        $signature = substr($header, 0, 4);
        if ($signature === "\x00\x01\x00\x00") {
            $signature = 'true';
        }
        if (!isset($fontFormats[$signature]) || !in_array($detectedMime, [$fontFormats[$signature][0], 'application/octet-stream', 'application/x-font-ttf', 'application/x-font-woff', 'application/font-woff', 'application/vnd.ms-opentype'], true)) {
            throw new HttpException(422, 'unsupported_font_format', 'Only valid WOFF, WOFF2, TTF and OTF font files are accepted.');
        }

        return ['mime_type' => $fontFormats[$signature][0], 'extension' => $fontFormats[$signature][1], 'file_size' => $size, 'width' => null, 'height' => null];
    }
}
