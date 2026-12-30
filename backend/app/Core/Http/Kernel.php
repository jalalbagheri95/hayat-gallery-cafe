<?php

declare(strict_types=1);

namespace Hayat\Core\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Database\DatabasePlatform;
use Hayat\Core\Logging\Logger;
use Hayat\Core\Security\SecurityHeaders;
use Hayat\Modules\Auth\Http\AuthController;
use Hayat\Modules\Backup\Http\BackupController;
use Hayat\Modules\Menu\Http\MenuController;
use Hayat\Modules\Media\Http\MediaController;
use Hayat\Modules\Publishing\Http\PublishingController;
use Hayat\Modules\Updater\Http\SystemController;

final class Kernel
{
    private Router $router;

    public function __construct(private readonly Config $config)
    {
        $this->router = new Router();
        $this->registerRoutes();
    }

    public function handle(Request $request): Response
    {
        $requestId = $request->requestId ?? $this->requestId();
        Logger::setRequestContext($requestId, $request->method, $request->path);
        try {
            $this->assertNotInMaintenance($request);
            $this->assertCurrentAdministratorSession($request);
            $response = $this->router->dispatch($request);
        } catch (HttpException $error) {
            if ($error->status >= 500) {
                Logger::error('API request failed.', [
                    'error_code' => $error->errorCode,
                    'status' => $error->status,
                    'message' => $error->getMessage(),
                ]);
            }
            $response = Response::json([
                'data' => null,
                'meta' => ['request_id' => $requestId],
                'error' => [
                    'code' => $error->errorCode,
                    'message' => $error->getMessage(),
                    'details' => $error->details === [] ? null : $error->details,
                ],
            ], $error->status);
        } catch (\Throwable $error) {
            Logger::error('Unhandled API exception.', [
                'exception' => $error::class,
                'message' => $error->getMessage(),
                'file' => $error->getFile(),
                'line' => $error->getLine(),
            ]);
            $debug = (bool) $this->config->get('app.debug', false);
            $response = Response::json([
                'data' => null,
                'meta' => ['request_id' => $requestId],
                'error' => [
                    'code' => 'internal_server_error',
                    'message' => $debug ? $error->getMessage() : 'An unexpected server error occurred.',
                    'details' => null,
                ],
            ], 500);
        }

        return $response->withHeaders([...SecurityHeaders::forCurrentRequest(), 'X-Request-ID' => $requestId]);
    }

    private function assertCurrentAdministratorSession(Request $request): void
    {
        $protectedAuthPaths = [
            '/api/v1/auth/me',
            '/api/v1/auth/password',
            '/api/v1/auth/profile',
            '/api/v1/auth/admins',
        ];
        if (!str_starts_with($request->path, '/api/v1/admin/') && !in_array($request->path, $protectedAuthPaths, true)) {
            return;
        }

        $sessions = new \Hayat\Core\Security\SessionManager($this->config);
        $adminId = $sessions->adminId();
        if ($adminId === null) {
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }

        try {
            $connection = DatabaseConnection::connect($this->config);
            $statement = $connection->prepare('SELECT is_active, password_changed_at FROM admin_users WHERE id = :id LIMIT 1');
            $statement->execute(['id' => $adminId]);
            $admin = $statement->fetch();
        } catch (\Throwable) {
            throw new HttpException(503, 'database_unavailable', 'The application database is not available.');
        }

        $storedPasswordChangedAt = is_array($admin) && is_string($admin['password_changed_at'] ?? null)
            ? $admin['password_changed_at']
            : null;
        if (!is_array($admin) || (int) ($admin['is_active'] ?? 0) !== 1
            || $storedPasswordChangedAt !== $sessions->passwordChangedAt()
        ) {
            throw new HttpException(401, 'authentication_required', 'This administrator session is no longer valid. Sign in again.');
        }
    }

    private function assertNotInMaintenance(Request $request): void
    {
        if (!in_array(strtoupper($request->method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || in_array($request->path, ['/api/v1/auth/login', '/api/v1/auth/logout'], true)
        ) {
            return;
        }
        try {
            $connection = DatabaseConnection::connect($this->config);
            $maintenance = (int) $connection->query('SELECT maintenance_mode FROM system_state WHERE id = 1')->fetchColumn();
        } catch (\Throwable) {
            return;
        }
        if ($maintenance === 1) {
            throw new HttpException(503, 'maintenance_in_progress', 'The application is temporarily read-only while a backup, restore or update operation is running.');
        }
    }

    private function registerRoutes(): void
    {
        $auth = new AuthController($this->config);
        $this->router->get('/api/v1/auth/csrf', [$auth, 'csrf']);
        $this->router->post('/api/v1/auth/login', [$auth, 'login']);
        $this->router->get('/api/v1/auth/me', [$auth, 'me']);
        $this->router->post('/api/v1/auth/logout', [$auth, 'logout']);
        $this->router->post('/api/v1/auth/password', [$auth, 'changePassword']);
        $this->router->post('/api/v1/auth/profile', [$auth, 'updateProfile']);
        $this->router->post('/api/v1/auth/admins', [$auth, 'createAdmin']);

        $menu = new MenuController($this->config);
        $this->router->get('/api/v1/menu', [$menu, 'publicMenu']);
        $this->router->get('/api/v1/admin/draft', [$menu, 'draft']);
        $this->router->get('/api/v1/admin/categories', [$menu, 'categories']);
        $this->router->post('/api/v1/admin/categories', [$menu, 'createCategory']);
        $this->router->put('/api/v1/admin/categories/{id}', [$menu, 'updateCategory']);
        $this->router->delete('/api/v1/admin/categories/{id}', [$menu, 'deleteCategory']);
        $this->router->post('/api/v1/admin/categories/{id}/move', [$menu, 'moveCategory']);
        $this->router->get('/api/v1/admin/products', [$menu, 'products']);
        $this->router->post('/api/v1/admin/products', [$menu, 'createProduct']);
        $this->router->put('/api/v1/admin/products/{id}', [$menu, 'updateProduct']);
        $this->router->delete('/api/v1/admin/products/{id}', [$menu, 'deleteProduct']);
        $this->router->post('/api/v1/admin/products/{id}/move', [$menu, 'moveProduct']);
        $this->router->post('/api/v1/admin/products/bulk-price', [$menu, 'bulkAdjustPrices']);
        $this->router->get('/api/v1/admin/settings', [$menu, 'settings']);
        $this->router->put('/api/v1/admin/settings', [$menu, 'updateSettings']);

        $media = new MediaController($this->config);
        $this->router->get('/api/v1/admin/media', [$media, 'index']);
        $this->router->post('/api/v1/admin/media', [$media, 'upload']);
        $this->router->delete('/api/v1/admin/media/{id}', [$media, 'delete']);

        $publishing = new PublishingController($this->config);
        $this->router->post('/api/v1/admin/draft/import', [$publishing, 'importDraft']);
        $this->router->post('/api/v1/admin/publish', [$publishing, 'publish']);
        $this->router->get('/api/v1/admin/revisions', [$publishing, 'revisions']);
        $this->router->get('/api/v1/admin/revisions/{id}', [$publishing, 'revision']);
        $this->router->post('/api/v1/admin/revisions/{id}/restore', [$publishing, 'restore']);

        $system = new SystemController($this->config);
        $this->router->get('/api/v1/admin/system', [$system, 'status']);
        $this->router->get('/api/v1/admin/system/updates', [$system, 'updates']);
        $this->router->get('/api/v1/admin/system/releases', [$system, 'releases']);
        $this->router->post('/api/v1/admin/system/update/check', [$system, 'check']);
        $this->router->post('/api/v1/admin/system/update/stage', [$system, 'stage']);
        $this->router->post('/api/v1/admin/system/update/install', [$system, 'install']);
        $this->router->post('/api/v1/admin/system/update/install-manual', [$system, 'installManual']);
        $this->router->post('/api/v1/admin/system/update/rollback', [$system, 'rollback']);

        $backups = new BackupController($this->config);
        $this->router->get('/api/v1/admin/backups', [$backups, 'index']);
        $this->router->post('/api/v1/admin/backups', [$backups, 'create']);
        $this->router->get('/api/v1/admin/backups/{id}/download', [$backups, 'download']);
        $this->router->post('/api/v1/admin/backups/restore', [$backups, 'restoreUpload']);
        $this->router->post('/api/v1/admin/backups/{id}/restore', [$backups, 'restoreStored']);

        $logs = new \Hayat\Modules\Logs\Http\LogsController($this->config);
        $this->router->get('/api/v1/admin/logs', [$logs, 'index']);
        $this->router->get('/api/v1/admin/logs/{file}', [$logs, 'show']);
        $this->router->get('/api/v1/admin/logs/{file}/download', [$logs, 'download']);
        $this->router->post('/api/v1/admin/logs/{file}/clear', [$logs, 'clear']);

        $this->router->get('/api/v1/health', function (): Response {
            try {
                $connection = DatabaseConnection::connect($this->config);
                $state = $connection->query('SELECT app_version, schema_version FROM system_state WHERE id = 1')->fetch();
                if (!is_array($state)) {
                    throw new \RuntimeException('System state is not initialized.');
                }
                $database = DatabasePlatform::detect($connection);
            } catch (\Throwable) {
                throw new HttpException(503, 'database_unavailable', 'The application database is not available.');
            }

            return Response::json([
                'data' => [
                    'status' => 'ok',
                    'application' => (string) $this->config->get('app.name', 'Hayat Gallery Cafe'),
                    'version' => (string) $state['app_version'],
                    'schema_version' => (int) $state['schema_version'],
                    'php' => PHP_VERSION,
                    'database' => [
                        'engine' => $database->engine,
                        'version' => $database->version,
                    ],
                ],
                'meta' => ['request_id' => $this->requestId()],
                'error' => null,
            ]);
        });
    }

    private function requestId(): string
    {
        return bin2hex(random_bytes(12));
    }
}
