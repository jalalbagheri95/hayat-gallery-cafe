<?php

declare(strict_types=1);

namespace Hayat\Modules\Menu\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Security\SessionManager;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;
use Hayat\Modules\Menu\Application\MenuInputValidator;
use Hayat\Modules\Menu\Infrastructure\MenuRepository;
use Hayat\Modules\Media\Infrastructure\MediaRepository;
use PDO;

final class MenuController
{
    private SessionManager $sessions;
    private MenuInputValidator $validator;
    private ?PDO $connection = null;
    private ?MenuRepository $repository = null;

    public function __construct(private readonly Config $config)
    {
        $this->sessions = new SessionManager($config);
        $this->validator = new MenuInputValidator();
    }

    public function publicMenu(Request $request): Response
    {
        $snapshot = $this->repository()->publishedSnapshot();
        if ($snapshot === null) {
            throw new HttpException(404, 'menu_not_published', 'The menu has not been published yet.');
        }
        return $this->success($snapshot);
    }

    public function draft(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->repository()->draftSnapshot());
    }

    public function categories(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->repository()->categories());
    }

    public function createCategory(Request $request): Response
    {
        $this->requireMutation($request);
        $data = $this->resolveMedia($this->validator->category($this->body($request)), 'image_media_id', 'image_url', 'image');
        $category = $this->repository()->createCategory($data);
        return $this->success($category, 201);
    }

    /** @param array<string, string> $params */
    public function updateCategory(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $id = $this->id($params, 'category');
        $data = $this->resolveMedia($this->validator->category($this->body($request)), 'image_media_id', 'image_url', 'image');
        $category = $this->repository()->updateCategory($id, $data);
        return $this->success($category);
    }

    /** @param array<string, string> $params */
    public function deleteCategory(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $this->repository()->deleteCategory($this->id($params, 'category'));
        return Response::empty();
    }

    /** @param array<string, string> $params */
    public function moveCategory(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $direction = $this->direction($this->body($request));
        $moved = $this->repository()->moveCategory($this->id($params, 'category'), $direction);
        return $this->success(['moved' => $moved, 'categories' => $this->repository()->categories()]);
    }

    public function products(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->repository()->products());
    }

    public function createProduct(Request $request): Response
    {
        $this->requireMutation($request);
        $data = $this->validator->product($this->body($request));
        $this->requireProductCategory($data['category_id']);
        $data = $this->resolveMedia($data, 'image_media_id', 'image_url', 'image');
        return $this->success($this->repository()->createProduct($data), 201);
    }

    /** @param array<string, string> $params */
    public function updateProduct(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $data = $this->validator->product($this->body($request));
        $this->requireProductCategory($data['category_id']);
        $data = $this->resolveMedia($data, 'image_media_id', 'image_url', 'image');
        return $this->success($this->repository()->updateProduct($this->id($params, 'product'), $data));
    }

    /** @param array<string, string> $params */
    public function deleteProduct(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $this->repository()->deleteProduct($this->id($params, 'product'));
        return Response::empty();
    }

    /** @param array<string, string> $params */
    public function moveProduct(Request $request, array $params): Response
    {
        $this->requireMutation($request);
        $direction = $this->direction($this->body($request));
        $moved = $this->repository()->moveProduct($this->id($params, 'product'), $direction);
        return $this->success(['moved' => $moved, 'products' => $this->repository()->products()]);
    }

    public function bulkAdjustPrices(Request $request): Response
    {
        $this->requireMutation($request);
        $percent = $this->body($request)['percent'] ?? null;
        if ((!is_int($percent) && !is_float($percent) && !(is_string($percent) && is_numeric($percent))) || !is_finite((float) $percent) || (float) $percent === 0.0 || (float) $percent < -90 || (float) $percent > 500) {
            throw new HttpException(422, 'invalid_price_adjustment', 'Price adjustment must be between -90 and 500 percent and cannot be zero.');
        }
        $affected = $this->repository()->adjustPrices((float) $percent);
        return $this->success(['affected' => $affected, 'products' => $this->repository()->products()]);
    }

    public function settings(Request $request): Response
    {
        $this->requireAdmin();
        return $this->success($this->repository()->settings());
    }

    public function updateSettings(Request $request): Response
    {
        $this->requireMutation($request);
        $data = $this->validator->settings($this->body($request));
        foreach ([
            ['logo_media_id', 'logo_url', 'image'],
            ['hero_image_media_id', 'hero_image_url', 'image'],
            ['hero_video_media_id', 'hero_video_url', 'video'],
            ['gallery_image_1_media_id', 'gallery_image_1_url', 'image'],
            ['gallery_image_2_media_id', 'gallery_image_2_url', 'image'],
        ] as [$idKey, $urlKey, $kind]) {
            $data = $this->resolveMedia($data, $idKey, $urlKey, $kind);
        }
        return $this->success($this->repository()->updateSettings($data));
    }

    private function requireAdmin(): string
    {
        $id = $this->sessions->adminId();
        if ($id === null) {
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }
        $user = (new AdminUserRepository($this->connection()))->findById($id);
        if ($user === null || (int) $user['is_active'] !== 1) {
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

    /** @param array<string, string> $params */
    private function id(array $params, string $type): string
    {
        $id = $params['id'] ?? '';
        if (!Uuid::isValid($id)) {
            throw new HttpException(404, $type . '_not_found', ucfirst($type) . ' was not found.');
        }
        return $id;
    }

    /** @param array<string, mixed> $body */
    private function direction(array $body): int
    {
        $direction = $body['direction'] ?? null;
        if (!in_array($direction, [-1, 1], true)) {
            throw new HttpException(422, 'invalid_move_direction', 'Move direction must be -1 or 1.');
        }
        return $direction;
    }

    private function requireProductCategory(?string $categoryId): void
    {
        if ($categoryId === null || !$this->repository()->categoryExists($categoryId)) {
            throw new HttpException(422, 'product_category_required', 'Choose an existing category for this product.');
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function resolveMedia(array $data, string $idKey, string $urlKey, string $expectedKind): array
    {
        $mediaId = $data[$idKey] ?? null;
        if ($mediaId === null) {
            return $data;
        }
        $media = (new MediaRepository($this->connection()))->findActive((string) $mediaId);
        if ($media === null) {
            throw new HttpException(422, 'media_not_available', 'Selected media file is not available.');
        }
        if (($media['media_type'] ?? null) !== $expectedKind) {
            throw new HttpException(422, 'media_type_mismatch', 'Selected media file has the wrong media type.');
        }
        $data[$urlKey] = (string) $media['public_url'];
        return $data;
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

    private function repository(): MenuRepository
    {
        return $this->repository ??= new MenuRepository($this->connection());
    }

    /** @param array<string, mixed> $data */
    private function success(array $data, int $status = 200): Response
    {
        return Response::json(['data' => $data, 'meta' => [], 'error' => null], $status);
    }
}
