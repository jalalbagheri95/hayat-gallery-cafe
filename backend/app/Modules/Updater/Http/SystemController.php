<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Security\SessionManager;
use Hayat\Modules\Updater\Application\UpdateService;
use PDO;

final class SystemController
{
    private SessionManager $sessions;
    private ?PDO $connection = null;
    private ?UpdateService $service = null;

    public function __construct(private readonly Config $config)
    {
        $this->sessions = new SessionManager($config);
    }

    public function status(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->service()->systemStatus());
    }

    public function updates(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->service()->updates());
    }

    public function releases(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->service()->releases());
    }

    public function check(Request $request): Response
    {
        $this->requireMutation($request);
        return $this->success($this->service()->check());
    }

    public function stage(Request $request): Response
    {
        $this->requireMutation($request);
        return $this->success($this->service()->stage(), 201);
    }

    public function install(Request $request): Response
    {
        $this->requireMutation($request);
        $body = $this->body($request);
        return $this->success($this->service()->install(
            $this->positiveInteger($body['update_id'] ?? null, 'update_id'),
        ));
    }

    public function installManual(Request $request): Response
    {
        $this->requireMutation($request);
        $upload = $request->files['update_archive'] ?? null;
        if (!is_array($upload)) throw new HttpException(422, 'manual_update_upload_invalid', 'An update ZIP file is required.');
        return $this->success($this->service()->installManualUpload($upload));
    }

    public function rollback(Request $request): Response
    {
        $this->requireMutation($request);
        return $this->success($this->service()->rollback($this->positiveInteger($this->body($request)['release_id'] ?? null, 'release_id')));
    }

    private function requireAdmin(): string
    {
        $id = $this->sessions->adminId();
        if ($id === null) {
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }
        $statement = $this->connection()->prepare('SELECT is_active FROM admin_users WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        if ((int) $statement->fetchColumn() !== 1) {
            $this->sessions->destroy();
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }
        return $id;
    }

    private function requireMutation(Request $request): string
    {
        $id = $this->requireAdmin();
        $this->sessions->verifyCsrf($request->headers['x-csrf-token'] ?? null);
        return $id;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        if ($request->json === null) {
            throw new HttpException(422, 'json_body_required', 'A JSON request body is required.');
        }
        return $request->json;
    }

    private function positiveInteger(mixed $value, string $field): int
    {
        $validated = filter_var($value, FILTER_VALIDATE_INT);
        if ($validated === false || $validated < 1) {
            throw new HttpException(422, 'invalid_integer', sprintf('Field %s must be a positive integer.', $field));
        }
        return $validated;
    }

    private function connection(): PDO
    {
        if ($this->connection === null) {
            try {
                $this->connection = DatabaseConnection::connect($this->config);
            } catch (\Throwable) {
                throw new HttpException(503, 'database_unavailable', 'The application database is not available.');
            }
        }
        return $this->connection;
    }

    private function service(): UpdateService
    {
        if ($this->service === null) {
            $this->service = new UpdateService($this->config, $this->connection(), $this->sessions->adminId());
        }
        return $this->service;
    }

    /** @param array<string, mixed>|list<array<string, mixed>> $data */
    private function success(array $data, int $status = 200): Response
    {
        return Response::json(['data' => $data, 'meta' => [], 'error' => null], $status);
    }
}
