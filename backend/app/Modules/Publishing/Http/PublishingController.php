<?php

declare(strict_types=1);

namespace Hayat\Modules\Publishing\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Security\SessionManager;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;
use Hayat\Modules\Media\Infrastructure\MediaRepository;
use Hayat\Modules\Menu\Application\MenuInputValidator;
use Hayat\Modules\Menu\Infrastructure\MenuRepository;
use Hayat\Modules\Publishing\Application\PublishingService;
use Hayat\Modules\Publishing\Infrastructure\RevisionRepository;
use PDO;

final class PublishingController
{
    private SessionManager $sessions;
    private ?PDO $connection = null;
    private ?PublishingService $service = null;

    public function __construct(private readonly Config $config)
    {
        $this->sessions = new SessionManager($config);
    }

    public function publish(Request $request): Response
    {
        $adminId = $this->requireMutation($request);
        $body = $this->body($request);
        $draftVersion = $this->positiveInteger($body['expected_draft_version'] ?? null, 'expected_draft_version');
        $expectedRevision = $body['expected_revision_id'] ?? null;
        if ($expectedRevision !== null) {
            $expectedRevision = $this->positiveInteger($expectedRevision, 'expected_revision_id');
        }
        $summary = $body['summary'] ?? '';
        if (!is_string($summary) || !mb_check_encoding($summary, 'UTF-8') || mb_strlen($summary, 'UTF-8') > 500) {
            throw new HttpException(422, 'invalid_revision_summary', 'Revision summary must be text no longer than 500 characters.');
        }

        return $this->success($this->service()->publish($adminId, $draftVersion, $expectedRevision, trim($summary)), 201);
    }

    public function revisions(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->service()->revisions());
    }

    public function importDraft(Request $request): Response
    {
        $this->requireMutation($request);
        $body = $this->body($request);
        $draftVersion = $this->positiveInteger($body['expected_draft_version'] ?? null, 'expected_draft_version');
        $snapshot = $body['snapshot'] ?? null;
        if (!is_array($snapshot)) {
            throw new HttpException(422, 'invalid_import_snapshot', 'A valid menu snapshot is required.');
        }
        return $this->success($this->service()->replaceDraft($snapshot, $draftVersion));
    }

    /** @param array<string, string> $params */
    public function revision(Request $request, array $params): Response
    {
        $this->requireAdmin();
        return $this->success($this->service()->revision($this->revisionId($params)));
    }

    /** @param array<string, string> $params */
    public function restore(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $draftVersion = $this->positiveInteger($this->body($request)['expected_draft_version'] ?? null, 'expected_draft_version');
        return $this->success($this->service()->restore($this->revisionId($params), $draftVersion));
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

    /** @param array<string, string> $params */
    private function revisionId(array $params): int
    {
        return $this->positiveInteger($params['id'] ?? null, 'revision_id');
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

    private function service(): PublishingService
    {
        if ($this->service === null) {
            $connection = $this->connection();
            $this->service = new PublishingService(
                $connection,
                new MenuRepository($connection),
                new RevisionRepository($connection),
                new MenuInputValidator(),
                new MediaRepository($connection),
            );
        }
        return $this->service;
    }

    /** @param array<string, mixed>|list<array<string, mixed>> $data */
    private function success(array $data, int $status = 200): Response
    {
        return Response::json(['data' => $data, 'meta' => [], 'error' => null], $status);
    }
}
