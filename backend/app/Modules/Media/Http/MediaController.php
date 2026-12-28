<?php

declare(strict_types=1);

namespace Hayat\Modules\Media\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Security\SessionManager;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Media\Application\MediaFileInspector;
use Hayat\Modules\Media\Application\MediaService;
use Hayat\Modules\Media\Infrastructure\MediaRepository;
use Hayat\Modules\Media\Infrastructure\MediaStorage;
use PDO;

final class MediaController
{
    private SessionManager $sessions;
    private ?PDO $connection = null;
    private ?MediaService $service = null;

    public function __construct(private readonly Config $config)
    {
        $this->sessions = new SessionManager($config);
    }

    public function index(Request $request): Response
    {
        $this->requireAdmin();
        $kind = $request->query['type'] ?? null;
        if ($kind !== null && !in_array($kind, ['image', 'video', 'font'], true)) {
            throw new HttpException(422, 'invalid_media_filter', 'Media filter must be image, video or font.');
        }
        return $this->success($this->service()->list(is_string($kind) ? $kind : null));
    }

    public function upload(Request $request): Response
    {
        $adminId = $this->requireAdmin();
        $this->sessions->verifyCsrf($request->headers['x-csrf-token'] ?? null);
        $kind = $request->form['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, ['image', 'video', 'font'], true)) {
            throw new HttpException(422, 'invalid_media_type', 'Media type must be image, video or font.');
        }
        $file = $request->files['file'] ?? null;
        if (!is_array($file)) {
            throw new HttpException(422, 'file_required', 'Select a file to upload.');
        }
        return $this->success($this->service()->upload($file, $kind, $adminId), 201);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $this->requireAdmin();
        $this->sessions->verifyCsrf($request->headers['x-csrf-token'] ?? null);
        $id = $params['id'] ?? '';
        if (!Uuid::isValid($id)) {
            throw new HttpException(404, 'media_not_found', 'Media file was not found.');
        }
        $this->service()->delete($id);
        return Response::empty();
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

    private function service(): MediaService
    {
        return $this->service ??= new MediaService(
            new MediaRepository($this->connection()),
            new MediaStorage($this->config, new MediaFileInspector()),
        );
    }

    /** @param array<string, mixed>|list<array<string, mixed>> $data */
    private function success(array $data, int $status = 200): Response
    {
        return Response::json(['data' => $data, 'meta' => [], 'error' => null], $status);
    }
}
