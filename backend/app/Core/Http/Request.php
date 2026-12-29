<?php

declare(strict_types=1);

namespace Hayat\Core\Http;

final class Request
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $json
     * @param array<string, mixed> $form
     * @param array<string, mixed> $files
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers = [],
        public readonly array $query = [],
        public readonly ?array $json = null,
        public readonly array $form = [],
        public readonly array $files = [],
        public readonly ?string $requestId = null,
    ) {
    }

    public static function fromGlobals(int $maxBytes = 2_097_152, int $maxUploadBytes = 62_914_560, ?string $requestId = null): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $headers = [];
        if (function_exists('getallheaders')) {
            foreach (getallheaders() ?: [] as $name => $value) {
                if (is_string($value)) {
                    $headers[strtolower((string) $name)] = $value;
                }
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_') && is_string($value)) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $json = null;
        $form = [];
        $files = [];
        $contentType = strtolower($headers['content-type'] ?? '');
        $isMultipart = str_starts_with($contentType, 'multipart/form-data');
        $requestLimit = $isMultipart ? $maxUploadBytes : $maxBytes;
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > $requestLimit) {
            throw new HttpException(413, 'request_too_large', 'Request body exceeds the configured limit.');
        }

        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            if ($isMultipart) {
                $form = $_POST;
                $files = $_FILES;
            } else {
                $raw = file_get_contents('php://input');
                if (!is_string($raw)) {
                    throw new HttpException(400, 'invalid_request_body', 'Request body could not be read.');
                }
                if (strlen($raw) > $maxBytes) {
                    throw new HttpException(413, 'request_too_large', 'Request body exceeds the configured limit.');
                }
                if (trim($raw) !== '') {
                    if (!str_contains($contentType, 'application/json')) {
                        throw new HttpException(415, 'unsupported_media_type', 'This endpoint expects application/json or multipart/form-data.');
                    }
                    try {
                        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        throw new HttpException(400, 'invalid_json', 'Request body contains invalid JSON.');
                    }
                    if (!is_array($decoded)) {
                        throw new HttpException(400, 'invalid_json_shape', 'JSON request body must be an object or array.');
                    }
                    $json = $decoded;
                }
            }
        }

        return new self($method, $path, $headers, $_GET, $json, $form, $files, $requestId);
    }
}
