<?php

declare(strict_types=1);

namespace Hayat\Modules\Logs\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Logging\Logger;
use Hayat\Core\Security\SessionManager;

final class LogsController
{
    private SessionManager $sessions;

    public function __construct(Config $config)
    {
        $this->sessions = new SessionManager($config);
    }

    public function index(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success(['files' => Logger::files()]);
    }

    public function show(Request $request, array $params): Response
    {
        $this->requireAdmin();
        $file = (string) ($params['file'] ?? '');
        $this->validateFile($file);
        $metadata = $this->metadata($file);
        return $this->success([
            ...$metadata,
            'content' => Logger::tail($file, (int) ($request->query['lines'] ?? 300)),
        ]);
    }

    public function download(Request $request, array $params): Response
    {
        $this->requireAdmin();
        $file = (string) ($params['file'] ?? '');
        $this->validateFile($file);
        try {
            $path = Logger::pathForDownload($file);
        } catch (\RuntimeException) {
            throw new HttpException(404, 'log_file_not_found', 'The selected log file is not available.');
        }
        return Response::downloadFile($path, $file, (int) filesize($path));
    }

    public function clear(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $file = (string) ($params['file'] ?? '');
        if (!in_array($file, ['app.log', 'php-error.log'], true)) {
            throw new HttpException(422, 'invalid_log_file', 'Only active log files can be cleared.');
        }
        try {
            Logger::clear($file);
        } catch (\Throwable $error) {
            Logger::error('Could not clear an application log.', [
                'file' => $file,
                'exception' => $error::class,
                'message' => $error->getMessage(),
            ]);
            throw new HttpException(500, 'log_clear_failed', 'The selected log file could not be cleared.');
        }
        Logger::info('Administrator cleared an application log.', ['file' => $file]);
        return $this->success(['cleared' => $file]);
    }

    private function metadata(string $file): array
    {
        foreach (Logger::files() as $metadata) {
            if ($metadata['file'] === $file) {
                return $metadata;
            }
        }
        throw new HttpException(404, 'log_file_not_found', 'The selected log file is not available.');
    }

    private function validateFile(string $file): void
    {
        if (!in_array($file, ['app.log', 'app.log.1', 'php-error.log', 'php-error.log.1'], true)) {
            throw new HttpException(404, 'log_file_not_found', 'The selected log file was not found.');
        }
    }

    private function requireAdmin(): void
    {
        if ($this->sessions->adminId() === null) {
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }
    }

    private function requireMutation(Request $request): void
    {
        $this->requireAdmin();
        $this->sessions->verifyCsrf($request->headers['x-csrf-token'] ?? null);
    }

    private function success(array $data): Response
    {
        return Response::json(['data' => $data, 'meta' => [], 'error' => null]);
    }
}
