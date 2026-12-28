<?php

declare(strict_types=1);

namespace Hayat\Core\Http;

final class Response
{
    /** @param array<string, string> $headers */
    private function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        private readonly ?string $filePath = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return new self($status, ['Content-Type' => 'application/json; charset=utf-8', ...$headers], $body);
    }

    public static function empty(int $status = 204, array $headers = []): self
    {
        return new self($status, $headers, '');
    }

    public static function downloadFile(string $path, string $fileName, int $size): self
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName) ?: 'download.bin';
        return new self(200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ], '', $path);
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        return new self($this->status, array_merge($this->headers, $headers), $this->body, $this->filePath);
    }

    public function send(): never
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->filePath !== null) {
            $stream = @fopen($this->filePath, 'rb');
            if ($stream === false) {
                http_response_code(404);
                exit;
            }
            fpassthru($stream);
            fclose($stream);
        } else {
            echo $this->body;
        }
        exit;
    }
}
