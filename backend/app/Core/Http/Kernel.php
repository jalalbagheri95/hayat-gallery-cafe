<?php

declare(strict_types=1);

namespace Hayat\Core\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Modules\Auth\Http\AuthController;
use Hayat\Modules\Menu\Http\MenuController;
use Hayat\Modules\Media\Http\MediaController;
use Hayat\Modules\Publishing\Http\PublishingController;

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
        try {
            $response = $this->router->dispatch($request);
        } catch (HttpException $error) {
            $response = Response::json([
                'data' => null,
                'meta' => ['request_id' => $this->requestId()],
                'error' => [
                    'code' => $error->errorCode,
                    'message' => $error->getMessage(),
                    'details' => $error->details === [] ? null : $error->details,
                ],
            ], $error->status);
        } catch (\Throwable $error) {
            error_log(sprintf('[hayat-api] %s: %s', $error::class, $error->getMessage()));
            $debug = (bool) $this->config->get('app.debug', false);
            $response = Response::json([
                'data' => null,
                'meta' => ['request_id' => $this->requestId()],
                'error' => [
                    'code' => 'internal_server_error',
                    'message' => $debug ? $error->getMessage() : 'An unexpected server error occurred.',
                    'details' => null,
                ],
            ], 500);
        }

        return $response->withHeaders([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "frame-ancestors 'none'",
        ]);
    }

    private function registerRoutes(): void
    {
        $auth = new AuthController($this->config);
        $this->router->get('/api/v1/auth/csrf', [$auth, 'csrf']);
        $this->router->post('/api/v1/auth/login', [$auth, 'login']);
        $this->router->get('/api/v1/auth/me', [$auth, 'me']);
        $this->router->post('/api/v1/auth/logout', [$auth, 'logout']);
        $this->router->post('/api/v1/auth/password', [$auth, 'changePassword']);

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

        $this->router->get('/api/v1/health', function (): Response {
            try {
                $connection = DatabaseConnection::connect($this->config);
                $connection->query('SELECT 1')->fetchColumn();
            } catch (\Throwable) {
                throw new HttpException(503, 'database_unavailable', 'The application database is not available.');
            }

            return Response::json([
                'data' => [
                    'status' => 'ok',
                    'application' => (string) $this->config->get('app.name', 'Hayat Gallery Cafe'),
                    'version' => (string) $this->config->get('app.version', '0.0.0'),
                    'php' => PHP_VERSION,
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
