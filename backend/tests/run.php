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
$assertSame('database_unavailable', json_decode($health->body, true, 512, JSON_THROW_ON_ERROR)['error']['code'], 'Health error should not expose connection details');

$migration = require dirname(__DIR__) . '/database/migrations/20261228000100_create_system_state.php';
$assertTrue($migration instanceof MigrationInterface, 'Initial migration should implement the migration contract');
$authMigration = require dirname(__DIR__) . '/database/migrations/20261228000200_create_admin_auth_tables.php';
$assertTrue($authMigration instanceof MigrationInterface, 'Auth migration should implement the migration contract');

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

fwrite(STDOUT, sprintf("PASS: %d backend foundation assertions\n", $assertions));
