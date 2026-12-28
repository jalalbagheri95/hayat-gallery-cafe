<?php

declare(strict_types=1);

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Database\MigrationInterface;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Kernel;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Http\Router;
use Hayat\Core\Security\SessionManager;
use Hayat\Core\Security\SecurityHeaders;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Media\Application\MediaFileInspector;
use Hayat\Modules\Menu\Application\MenuInputValidator;

$config = require dirname(__DIR__) . '/app/bootstrap.php';

$assertions = 0;
$assertSame = static function (mixed $expected, mixed $actual, string $message) use (&$assertions): void {
    $assertions++;
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('%s; expected %s, got %s', $message, var_export($expected, true), var_export($actual, true)));
    }
};
$assertTrue = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$router = new Router();
$router->get('/api/v1/items/{id}', static fn (Request $request, array $params): Response => Response::json(['data' => ['id' => $params['id']]]));
$response = $router->dispatch(new Request('GET', '/api/v1/items/abc%20123'));
$assertSame(200, $response->status, 'Router should return the handler response status');
$assertSame('abc 123', json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['data']['id'], 'Router should decode path parameters');

try {
    $router->dispatch(new Request('POST', '/api/v1/items/1'));
    throw new RuntimeException('Router should reject unsupported methods.');
} catch (HttpException $error) {
    $assertSame(405, $error->status, 'Unsupported method should return 405');
    $assertSame('method_not_allowed', $error->errorCode, 'Unsupported method should have a stable error code');
}

try {
    $router->dispatch(new Request('GET', '/api/v1/missing'));
    throw new RuntimeException('Router should reject unknown routes.');
} catch (HttpException $error) {
    $assertSame(404, $error->status, 'Unknown route should return 404');
}

$jsonResponse = Response::json(['message' => 'سلام'], 201)->withHeaders(['X-Test' => 'present']);
$assertSame(201, $jsonResponse->status, 'JSON response should preserve status');
$assertTrue(str_contains($jsonResponse->body, 'سلام'), 'JSON response should preserve Unicode');
$assertSame('present', $jsonResponse->headers['X-Test'], 'Response should support additional headers');

$testConfig = new Config(['app' => ['debug' => true], 'database' => ['host' => 'localhost']]);
$assertSame(true, $testConfig->get('app.debug'), 'Config should resolve nested values');
$assertSame('fallback', $testConfig->get('app.missing', 'fallback'), 'Config should return defaults for missing keys');

try {
    DatabaseConnection::connect(new Config(['database' => ['host' => '127.0.0.1', 'name' => '', 'username' => '']]));
    throw new RuntimeException('Database connection should reject missing database name.');
} catch (RuntimeException $error) {
    $assertTrue(str_contains($error->getMessage(), 'database.name'), 'Database config validation should identify missing database name');
}

$kernel = new Kernel($config);
$health = $kernel->handle(new Request('GET', '/api/v1/health'));
$assertSame(503, $health->status, 'Health endpoint should report unavailable DB as 503');
$assertSame('nosniff', $health->headers['X-Content-Type-Options'], 'API should include security headers');
$assertSame('no-store', $health->headers['Cache-Control'], 'API responses should not be cached');
$assertSame('DENY', $health->headers['X-Frame-Options'], 'API should deny framing');
$assertTrue(str_contains($health->headers['Content-Security-Policy'], "default-src 'none'"), 'API should use a restrictive content security policy');
$assertSame('same-origin', $health->headers['Cross-Origin-Resource-Policy'], 'API should restrict resource sharing to same origin');
$assertTrue(!isset($health->headers['Strict-Transport-Security']), 'HSTS should not be sent over HTTP');
$assertSame('database_unavailable', json_decode($health->body, true, 512, JSON_THROW_ON_ERROR)['error']['code'], 'Health error should not expose connection details');

$migration = require dirname(__DIR__) . '/database/migrations/20261228000100_create_system_state.php';
$assertTrue($migration instanceof MigrationInterface, 'Initial migration should implement the migration contract');
$authMigration = require dirname(__DIR__) . '/database/migrations/20261228000200_create_admin_auth_tables.php';
$assertTrue($authMigration instanceof MigrationInterface, 'Auth migration should implement the migration contract');
$menuMigration = require dirname(__DIR__) . '/database/migrations/20261228000300_create_menu_draft_tables.php';
$assertTrue($menuMigration instanceof MigrationInterface, 'Menu migration should implement the migration contract');
$mediaMigration = require dirname(__DIR__) . '/database/migrations/20261228000400_create_media_storage.php';
$assertTrue($mediaMigration instanceof MigrationInterface, 'Media migration should implement the migration contract');
$publishingMigration = require dirname(__DIR__) . '/database/migrations/20261228000500_create_publishing_revisions.php';
$assertTrue($publishingMigration instanceof MigrationInterface, 'Publishing migration should implement the migration contract');
$securityMigration = require dirname(__DIR__) . '/database/migrations/20261228000600_harden_login_attempt_retention.php';
$assertTrue($securityMigration instanceof MigrationInterface, 'Security hardening migration should implement the migration contract');

$sessionConfig = new Config([
    'app' => ['environment' => 'development'],
    'session' => ['name' => 'HAYAT_TEST_SESS', 'idle_timeout' => 1800, 'absolute_timeout' => 3600],
]);
$sessions = new SessionManager($sessionConfig);
$sessions->start();
$csrfBeforeLogin = $sessions->csrfToken();
$assertSame(64, strlen($csrfBeforeLogin), 'CSRF token should contain 256 bits of entropy');
$sessions->verifyCsrf($csrfBeforeLogin);
try {
    $sessions->verifyCsrf('invalid-token');
    throw new RuntimeException('Invalid CSRF token should be rejected.');
} catch (HttpException $error) {
    $assertSame(403, $error->status, 'Invalid CSRF token should return 403');
}
$sessionIdBeforeLogin = session_id();
$sessions->authenticate('00000000-0000-4000-8000-000000000001', 'admin@example.test');
$assertTrue(session_id() !== $sessionIdBeforeLogin, 'Session ID should rotate after authentication');
$assertSame('00000000-0000-4000-8000-000000000001', $sessions->adminId(), 'Authenticated admin ID should be stored server-side');
$csrfAfterLogin = $sessions->csrfToken();
$assertTrue(!hash_equals($csrfBeforeLogin, $csrfAfterLogin), 'CSRF token should rotate after authentication');
$cookieParams = session_get_cookie_params();
$assertSame(true, $cookieParams['httponly'], 'Session cookie should be HttpOnly');
$assertSame('Lax', $cookieParams['samesite'], 'Session cookie should use SameSite=Lax');
$sessions->destroy();
$assertSame(PHP_SESSION_NONE, session_status(), 'Destroyed session should close the server-side session');

$productionSessions = new SessionManager(new Config([
    'app' => ['environment' => 'production'],
    'session' => ['name' => 'HAYAT_PROD_SESS', 'idle_timeout' => 1800, 'absolute_timeout' => 3600],
]));
try {
    $productionSessions->start();
    throw new RuntimeException('Production session should require HTTPS.');
} catch (HttpException $error) {
    $assertSame(400, $error->status, 'Production session over HTTP should be rejected');
    $assertSame('https_required', $error->errorCode, 'HTTPS enforcement should return a stable error code');
}
$_SERVER['HTTPS'] = 'on';
$secureHeaders = SecurityHeaders::forCurrentRequest();
$assertSame('max-age=31536000', $secureHeaders['Strict-Transport-Security'] ?? null, 'HTTPS responses should enable HSTS');
$secureProductionSessions = new SessionManager(new Config([
    'app' => ['environment' => 'production'],
    'session' => ['name' => 'HAYAT_SECURE_SESS', 'idle_timeout' => 1800, 'absolute_timeout' => 3600],
]));
$secureProductionSessions->start();
$assertSame(true, session_get_cookie_params()['secure'], 'Production HTTPS session cookie should use Secure');
$secureProductionSessions->destroy();
unset($_SERVER['HTTPS']);

$authKernel = new Kernel($sessionConfig);
$csrfResponse = $authKernel->handle(new Request('GET', '/api/v1/auth/csrf'));
$assertSame(200, $csrfResponse->status, 'CSRF bootstrap endpoint should create an anonymous session in development');
$csrfPayload = json_decode($csrfResponse->body, true, 512, JSON_THROW_ON_ERROR);
$assertSame(64, strlen((string) ($csrfPayload['data']['csrf_token'] ?? '')), 'CSRF endpoint should return a token');
$unauthenticated = $authKernel->handle(new Request('GET', '/api/v1/auth/me'));
$assertSame(401, $unauthenticated->status, 'Admin identity endpoint should reject anonymous sessions');
$csrfRejected = $authKernel->handle(new Request('POST', '/api/v1/auth/logout'));
$assertSame(403, $csrfRejected->status, 'Logout should reject a request without a CSRF token');
$adminDraft = $authKernel->handle(new Request('GET', '/api/v1/admin/draft'));
$assertSame(401, $adminDraft->status, 'Draft API should reject anonymous users');
$adminWrite = $authKernel->handle(new Request('POST', '/api/v1/admin/categories', ['content-type' => 'application/json'], [], ['name_fa' => 'دسته']));
$assertSame(401, $adminWrite->status, 'Draft writes should reject anonymous users before database access');
$mediaList = $authKernel->handle(new Request('GET', '/api/v1/admin/media'));
$assertSame(401, $mediaList->status, 'Media library should reject anonymous users');
$mediaUpload = $authKernel->handle(new Request('POST', '/api/v1/admin/media'));
$assertSame(401, $mediaUpload->status, 'Media upload should reject anonymous users');
$mediaDelete = $authKernel->handle(new Request('DELETE', '/api/v1/admin/media/00000000-0000-4000-8000-000000000001'));
$assertSame(401, $mediaDelete->status, 'Media deletion should reject anonymous users');
$publishUnauthorized = $authKernel->handle(new Request('POST', '/api/v1/admin/publish'));
$assertSame(401, $publishUnauthorized->status, 'Publishing should reject anonymous users');
$draftImportUnauthorized = $authKernel->handle(new Request('POST', '/api/v1/admin/draft/import'));
$assertSame(401, $draftImportUnauthorized->status, 'Draft import should reject anonymous users');
$revisionListUnauthorized = $authKernel->handle(new Request('GET', '/api/v1/admin/revisions'));
$assertSame(401, $revisionListUnauthorized->status, 'Revision history should reject anonymous users');
$revisionDetailUnauthorized = $authKernel->handle(new Request('GET', '/api/v1/admin/revisions/1'));
$assertSame(401, $revisionDetailUnauthorized->status, 'Revision detail should reject anonymous users');
$revisionRestoreUnauthorized = $authKernel->handle(new Request('POST', '/api/v1/admin/revisions/1/restore'));
$assertSame(401, $revisionRestoreUnauthorized->status, 'Revision restore should reject anonymous users');
$publicMenuUnavailable = $authKernel->handle(new Request('GET', '/api/v1/menu'));
$assertSame(503, $publicMenuUnavailable->status, 'Public menu API should report unavailable database as 503');

$validator = new MenuInputValidator();
$category = $validator->category(['name_fa' => 'قهوه', 'name_en' => 'Coffee', 'sort_order' => 2, 'is_active' => true]);
$assertSame('قهوه', $category['name_fa'], 'Category validator should preserve Persian text');
$assertSame(2, $category['sort_order'], 'Category validator should normalize sort order');
try {
    $validator->category(['name_fa' => '', 'name_en' => '']);
    throw new RuntimeException('Category without a name should be rejected.');
} catch (HttpException $error) {
    $assertSame('category_name_required', $error->errorCode, 'Category name is required');
}
try {
    $validator->category(['name_fa' => 'bad', 'image_url' => 'javascript:alert(1)']);
    throw new RuntimeException('Unsafe image URL should be rejected.');
} catch (HttpException $error) {
    $assertSame('invalid_media_url', $error->errorCode, 'Unsafe image URL should be rejected');
}
try {
    $validator->category(['name_fa' => 'bad', 'image_url' => '/uploads/%2e%2e/private.txt']);
    throw new RuntimeException('Encoded path traversal should be rejected.');
} catch (HttpException $error) {
    $assertSame('invalid_media_url', $error->errorCode, 'Encoded path traversal should be rejected');
}
try {
    $validator->category(['name_fa' => 'bad', 'image_media_id' => 'not-a-uuid']);
    throw new RuntimeException('Invalid media ID should be rejected.');
} catch (HttpException $error) {
    $assertSame('invalid_media_id', $error->errorCode, 'Media ID should be validated as UUID');
}

$categoryId = Uuid::v4();
$assertTrue(Uuid::isValid($categoryId), 'Generated UUID should pass UUID validation');
$product = $validator->product([
    'category_id' => $categoryId,
    'name_fa' => 'لاته',
    'name_en' => 'Latte',
    'price' => 125.5,
    'variants' => [['name_fa' => 'بزرگ', 'price' => 150]],
    'is_available' => true,
    'is_active' => true,
    'is_featured' => false,
    'sort_order' => 0,
]);
$assertSame('125.50', $product['price'], 'Product price should be normalized to two decimals');
$assertSame('150.00', $product['variants'][0]['price'], 'Variant price should be normalized to two decimals');
try {
    $validator->product(['category_id' => 'not-a-uuid', 'name_en' => 'Bad Product']);
    throw new RuntimeException('Invalid product category ID should be rejected.');
} catch (HttpException $error) {
    $assertSame('invalid_category_id', $error->errorCode, 'Product category ID should be validated');
}

$settings = $validator->settings([
    'cafe_name_fa' => 'حیاط',
    'cafe_name_en' => 'Hayat',
    'default_language' => 'fa',
    'show_prices' => true,
    'design' => [
        'defaultTheme' => 'light',
        'colors' => ['lightBackground' => '#F7F7F1'],
        'layout' => ['menuLayout' => 'grid', 'productColumnsDesktop' => 4, 'showGridLines' => true],
        'homepage' => ['heroHeight' => 760, 'showGallery' => true, 'heroTitleFa' => 'حیاط؛ جایی برای مکث.'],
    ],
]);
$assertSame('حیاط', $settings['cafe_name_fa'], 'Settings validator should preserve brand text');
$assertSame('grid', $settings['design']['layout']['menuLayout'], 'Design layout allowlist should accept supported layout');
$assertSame(4, $settings['design']['layout']['productColumnsDesktop'], 'Design numeric layout should be normalized');
try {
    $validator->settings(['design' => ['colors' => ['lightBackground' => 'url(javascript:alert(1))']]]);
    throw new RuntimeException('Unsafe design color should be rejected.');
} catch (HttpException $error) {
    $assertSame('invalid_design_color', $error->errorCode, 'Design colors must be hex values');
}
try {
    $validator->settings(['design' => ['unknownSetting' => 'unexpected']]);
    throw new RuntimeException('Unknown design settings should be rejected.');
} catch (HttpException $error) {
    $assertSame('unknown_design_setting', $error->errorCode, 'Unknown design settings should be rejected');
}

$inspector = new MediaFileInspector();
$temporaryFiles = [];
$makeTemporaryFile = static function (string $bytes) use (&$temporaryFiles): string {
    $path = tempnam(sys_get_temp_dir(), 'hayat-media-test-');
    if (!is_string($path)) {
        throw new RuntimeException('Could not create a media test file.');
    }
    file_put_contents($path, $bytes);
    $temporaryFiles[] = $path;
    return $path;
};
try {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
    if (!is_string($png)) {
        throw new RuntimeException('PNG test fixture could not be decoded.');
    }
    $imageInfo = $inspector->inspect($makeTemporaryFile($png), 'image');
    $assertSame('png', $imageInfo['extension'], 'Image inspector should detect PNG by content');
    $assertSame(1, $imageInfo['width'], 'Image inspector should return image dimensions');
    $mp4Info = $inspector->inspect($makeTemporaryFile("\0\0\0\x18ftypisom\0\0\0\0"), 'video');
    $assertSame('mp4', $mp4Info['extension'], 'Video inspector should detect MP4 signature');
    $webmInfo = $inspector->inspect($makeTemporaryFile("\x1A\x45\xDF\xA3\x93\x42\x86\x81\x01"), 'video');
    $assertSame('webm', $webmInfo['extension'], 'Video inspector should detect WebM signature');
    $fontInfo = $inspector->inspect($makeTemporaryFile('wOF2' . str_repeat("\0", 20)), 'font');
    $assertSame('woff2', $fontInfo['extension'], 'Font inspector should detect WOFF2 signature');
    try {
        $inspector->inspect($makeTemporaryFile('<?php echo "not an image";'), 'image');
        throw new RuntimeException('Executable content should not be accepted as an image.');
    } catch (HttpException $error) {
        $assertSame('invalid_image', $error->errorCode, 'Executable content should be rejected as an image');
    }
    try {
        $inspector->inspect($makeTemporaryFile(str_repeat('x', 5_242_881)), 'image');
        throw new RuntimeException('Oversized image should be rejected.');
    } catch (HttpException $error) {
        $assertSame(413, $error->status, 'Oversized image should return 413');
    }
} finally {
    foreach ($temporaryFiles as $path) {
        @unlink($path);
    }
}

$assertTrue(str_ends_with((string) $config->get('media.upload_root'), '/backend/uploads'), 'Default upload root should resolve to the project uploads directory');

$oldServer = $_SERVER;
$oldPost = $_POST;
$oldFiles = $_FILES;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/v1/admin/media';
$_SERVER['CONTENT_TYPE'] = 'multipart/form-data; boundary=test-boundary';
$_SERVER['CONTENT_LENGTH'] = '120';
$_POST = ['kind' => 'image'];
$_FILES = ['file' => ['name' => 'photo.png', 'tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_OK, 'size' => 10]];
$multipartRequest = Request::fromGlobals(2_097_152, 200);
$assertSame('image', $multipartRequest->form['kind'], 'Request should parse multipart form fields');
$assertSame('photo.png', $multipartRequest->files['file']['name'], 'Request should expose uploaded file metadata');
$_SERVER['CONTENT_LENGTH'] = '201';
try {
    Request::fromGlobals(2_097_152, 200);
    throw new RuntimeException('Oversized multipart request should be rejected.');
} catch (HttpException $error) {
    $assertSame(413, $error->status, 'Oversized multipart request should return 413');
}
$_SERVER = $oldServer;
$_POST = $oldPost;
$_FILES = $oldFiles;

fwrite(STDOUT, sprintf("PASS: %d backend assertions\n", $assertions));
