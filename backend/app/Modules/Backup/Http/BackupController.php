<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Security\SessionManager;
use Hayat\Modules\Backup\Application\BackupService;
use PDO;

final class BackupController
{
    private SessionManager $sessions;
    private ?PDO $connection = null;
    private ?BackupService $service = null;

    public function __construct(private readonly Config $config)
    {
        $this->sessions = new SessionManager($config);
    }

    public function index(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->service()->list());
    }

    public function create(Request $request): Response
    {
        $this->requireMutation($request);
        $passphrase = $this->requiredString($this->body($request)['passphrase'] ?? null, 'passphrase');
        $backup = $this->service()->createManual($passphrase);
        return $this->success($backup, 201);
    }

    /** @param array<string, string> $params */
    public function download(Request $request, array $params): Response
    {
        $this->requireAdmin();
        $download = $this->service()->downloadPath($this->positiveInteger((string) ($params['id'] ?? ''), 'id'));
        return Response::downloadFile($download['path'], $download['file_name'], $download['size']);
    }

    /** @param array<string, string> $params */
    public function restoreStored(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $body = $this->body($request);
        $passphrase = $this->requiredString($body['passphrase'] ?? null, 'passphrase');
        $preserveConfig = ($body['preserve_config'] ?? true) !== false;
        $result = $this->service()->restoreStored($this->positiveInteger((string) ($params['id'] ?? ''), 'id'), $passphrase, $preserveConfig);
        return $this->success([
            'restored_backup_id' => $result['restored_backup_id'],
            'pre_restore_backup_id' => $result['pre_restore_backup_id'],
            'app_version' => $result['manifest']['app_version'],
            'schema_version' => $result['manifest']['schema_version'],
        ]);
    }

    public function restoreUpload(Request $request): Response
    {
        $this->requireMutation($request);
        $passphrase = $this->requiredString($request->form['passphrase'] ?? null, 'passphrase');
        $preserveConfig = ($request->form['preserve_config'] ?? '1') !== '0';
        $upload = $request->files['backup_file'] ?? [];
        if (!is_array($upload)) throw new HttpException(422, 'backup_upload_invalid', 'A backup file is required.');
        $result = $this->service()->restoreUploaded($upload, $passphrase, $preserveConfig);
        return $this->success([
            'pre_restore_backup_id' => $result['pre_restore_backup_id'],
            'app_version' => $result['manifest']['app_version'],
            'schema_version' => $result['manifest']['schema_version'],
        ]);
    }

    private function requireAdmin(): string
    {
        $id = $this->sessions->adminId();
        if ($id === null) throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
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

    private function body(Request $request): array
    {
        if ($request->json === null) throw new HttpException(422, 'json_body_required', 'A JSON request body is required.');
        return $request->json;
    }

    private function requiredString(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 4096) {
            throw new HttpException(422, 'invalid_string', sprintf('Field %s must be a non-empty string.', $field));
        }
        return $value;
    }

    private function positiveInteger(string $value, string $field): int
    {
        $validated = filter_var($value, FILTER_VALIDATE_INT);
        if ($validated === false || $validated < 1) throw new HttpException(422, 'invalid_integer', sprintf('Field %s must be a positive integer.', $field));
        return $validated;
    }

    private function connection(): PDO
    {
        if ($this->connection === null) {
            try { $this->connection = DatabaseConnection::connect($this->config); }
            catch (\Throwable) { throw new HttpException(503, 'database_unavailable', 'The application database is not available.'); }
        }
        return $this->connection;
    }

    private function service(): BackupService
    {
        if ($this->service === null) $this->service = new BackupService($this->config, $this->connection(), $this->sessions->adminId());
        return $this->service;
    }

    private function success(array $data, int $status = 200): Response
    {
        return Response::json(['data' => $data, 'meta' => [], 'error' => null], $status);
    }
}
