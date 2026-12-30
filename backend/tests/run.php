<?php

declare(strict_types=1);

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Database\DatabaseCompatibility;
use Hayat\Core\Database\DatabasePlatform;
use Hayat\Core\Database\MigrationInterface;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Kernel;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Http\Router;
use Hayat\Core\Logging\Logger;
use Hayat\Core\Security\SessionManager;
use Hayat\Core\Security\SecurityHeaders;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Media\Application\MediaFileInspector;
use Hayat\Modules\Menu\Application\MenuInputValidator;
use Hayat\Modules\Backup\Application\BackupCrypto;
use Hayat\Modules\Backup\Http\BackupController;
use Hayat\Modules\Updater\Application\ReleaseManifestVerifier;
use Hayat\Modules\Updater\Application\UpdateArchiveValidator;
use Hayat\Modules\Updater\Infrastructure\ReleaseHttpClient;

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
$downloadParameters = (new ReflectionMethod(BackupController::class, 'download'))->getParameters();
$assertSame('array', (string) $downloadParameters[1]->getType(), 'Backup download handler must accept the router parameter array.');
$restoreParameters = (new ReflectionMethod(BackupController::class, 'restoreStored'))->getParameters();
$assertSame('array', (string) $restoreParameters[1]->getType(), 'Stored backup restore handler must accept the router parameter array.');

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
$releaseConfig = Config::load(dirname(__DIR__) . '/config');
$assertSame('1.2.6', $releaseConfig->get('app.version'), 'The default application configuration should match the 1.2.6 release.');

$loggerTestDirectory = sys_get_temp_dir() . '/hayat-logger-test-' . bin2hex(random_bytes(6));
$loggerTestConfig = new Config([
    'paths' => ['app_root' => $loggerTestDirectory],
    'logging' => ['directory' => $loggerTestDirectory . '/logs', 'max_file_bytes' => 262144],
]);
Logger::configure($loggerTestConfig);
Logger::setRequestContext('logger-test-request', 'GET', '/api/v1/test');
Logger::error('A test error with password=plain-text', [
    'password' => 'top-secret',
    'nested' => ['api_token' => 'another-secret', 'safe_value' => 'visible'],
]);
$loggerContent = Logger::tail('app.log', 10);
$assertTrue(str_contains($loggerContent, 'logger-test-request'), 'Application log should include the request ID.');
$assertTrue(str_contains($loggerContent, '[redacted]'), 'Application log should redact sensitive context and message values.');
$assertTrue(!str_contains($loggerContent, 'top-secret') && !str_contains($loggerContent, 'another-secret') && !str_contains($loggerContent, 'plain-text'), 'Application log must not retain secret values.');
$assertTrue(str_contains($loggerContent, 'visible'), 'Application log should preserve non-sensitive context.');
trigger_error('Logger PHP warning capture test', E_USER_WARNING);
$phpErrorLog = (string) @file_get_contents($loggerTestDirectory . '/logs/php-error.log');
$assertTrue(str_contains($phpErrorLog, 'Logger PHP warning capture test'), 'PHP warnings should be routed to the private PHP error log.');
$loggerFiles = Logger::files();
$assertSame(4, count($loggerFiles), 'Log manager should expose active and rotated app/PHP log files.');
for ($logChunk = 0; $logChunk < 70; $logChunk++) {
    Logger::info(str_repeat('x', 4000));
}
Logger::info('Rotation trigger entry');
$assertTrue((bool) array_filter(Logger::files(), static fn (array $file): bool => $file['file'] === 'app.log.1' && $file['exists']), 'Log files should rotate after reaching the configured size limit.');
Logger::clear('app.log');
$assertSame('', Logger::tail('app.log', 10), 'Clearing an active log should remove its previous entries.');
$invalidLogRejected = false;
try {
    Logger::tail('../application.php');
} catch (InvalidArgumentException) {
    $invalidLogRejected = true;
}
$assertTrue($invalidLogRejected, 'Log manager must reject paths outside the fixed log-file allowlist.');
Logger::configure($config);
Logger::setRequestContext('test-suite');
foreach (glob($loggerTestDirectory . '/logs/*') ?: [] as $logPath) {
    if (is_file($logPath)) {
        unlink($logPath);
    }
}
@rmdir($loggerTestDirectory . '/logs');
@rmdir($loggerTestDirectory);

$mariaDbPlatform = DatabasePlatform::fromServerInfo('5.5.5-10.6.18-MariaDB-1:10.6.18+maria~ubu2204', 'MariaDB Server');
$assertSame('mariadb', $mariaDbPlatform->engine, 'Database platform detection should identify MariaDB from its server metadata');
$assertSame('10.6.18', $mariaDbPlatform->version, 'Database platform detection should skip the MariaDB compatibility version prefix');
$mysqlPlatform = DatabasePlatform::fromServerInfo('8.0.34', 'MySQL Community Server - GPL');
$assertSame('mysql', $mysqlPlatform->engine, 'Database platform detection should identify MySQL from its server metadata');
$assertSame('8.0.34', $mysqlPlatform->version, 'Database platform detection should normalize the MySQL server version');
$unknownDatabaseRejected = false;
try {
    DatabasePlatform::fromServerInfo('8.0.34', 'Percona Server (GPL)');
} catch (RuntimeException) {
    $unknownDatabaseRejected = true;
}
$assertTrue($unknownDatabaseRejected, 'Database platform detection should reject database engines outside the supported list');
$dualDatabaseRequirements = ['min_mariadb' => '10.6.0', 'min_mysql' => '8.0.16'];
$assertSame([], DatabaseCompatibility::reasons('mariadb', '10.6.18', $dualDatabaseRequirements), 'MariaDB at the supported minimum should pass release compatibility');
$assertSame([], DatabaseCompatibility::reasons('mysql', '8.0.34', $dualDatabaseRequirements), 'MySQL at the supported minimum should pass release compatibility');
$assertTrue(DatabaseCompatibility::reasons('mysql', '8.0.15', $dualDatabaseRequirements) !== [], 'MySQL below the supported minimum should fail release compatibility');
$assertTrue(DatabaseCompatibility::reasons('mysql', '8.0.34', ['min_mariadb' => '10.6.0']) !== [], 'A legacy MariaDB-only release must not be treated as MySQL-compatible');
$assertTrue(DatabaseCompatibility::reasons('unknown', '1.0.0', $dualDatabaseRequirements) !== [], 'An unsupported database engine must fail release compatibility');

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
$releaseMigration = require dirname(__DIR__) . '/database/migrations/20261228000700_create_release_update_history.php';
$assertTrue($releaseMigration instanceof MigrationInterface, 'Release history migration should implement the migration contract');

$releaseKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$assertTrue($releaseKey !== false, 'A test signing key should be generated.');
$releaseKeyDetails = openssl_pkey_get_details($releaseKey);
$releasePublicKeyPath = tempnam(sys_get_temp_dir(), 'hayat-release-key-');
$assertTrue(is_string($releasePublicKeyPath) && is_array($releaseKeyDetails), 'A temporary release public key should be prepared.');
file_put_contents($releasePublicKeyPath, (string) $releaseKeyDetails['key']);
$releaseConfig = new Config(['updater' => [
    'public_key_path' => $releasePublicKeyPath,
    'allowed_hosts' => ['github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'],
    'max_archive_bytes' => 104857600,
]]);
$releaseManifest = [
    'manifest_version' => 1,
    'product' => 'hayat-gallery-cafe',
    'version' => '1.2.4',
    'commit' => str_repeat('a', 40),
    'built_at' => '2026-12-28T00:00:00Z',
    'min_php' => '8.3.0',
    'min_mariadb' => '10.6.0',
    'min_mysql' => '8.0.16',
    'schema_min' => 6,
    'schema_max' => 7,
    'schema_target' => 7,
    'update_archive' => ['file' => 'hayat-update-v1.2.4.zip', 'url' => 'https://github.com/example/repo/releases/download/v1.2.4/hayat-update-v1.2.4.zip', 'sha256' => str_repeat('b', 64), 'size' => 1024],
    'install_archive' => ['file' => 'hayat-install-v1.2.4.zip', 'url' => 'https://github.com/example/repo/releases/download/v1.2.4/hayat-install-v1.2.4.zip', 'sha256' => str_repeat('c', 64), 'size' => 2048],
];
$releaseManifestRaw = json_encode($releaseManifest, JSON_THROW_ON_ERROR);
$releaseSignature = '';
$assertTrue(openssl_sign($releaseManifestRaw, $releaseSignature, $releaseKey, OPENSSL_ALGO_SHA256), 'The test release manifest should be signed.');
$releaseHttp = new ReleaseHttpClient($releaseConfig);
$releaseVerifier = new ReleaseManifestVerifier($releaseConfig, $releaseHttp);
$verifiedManifest = $releaseVerifier->verify($releaseManifestRaw, $releaseSignature);
$assertSame('1.2.4', $verifiedManifest['version'], 'The verifier should accept a manifest signed by the trusted key.');
$assertSame('8.0.16', $verifiedManifest['min_mysql'], 'The verifier should retain the minimum MySQL version from a dual-engine manifest.');
$legacyManifest = $releaseManifest;
unset($legacyManifest['min_mysql']);
$legacyManifestRaw = json_encode($legacyManifest, JSON_THROW_ON_ERROR);
$legacyManifestSignature = '';
$assertTrue(openssl_sign($legacyManifestRaw, $legacyManifestSignature, $releaseKey, OPENSSL_ALGO_SHA256), 'The legacy test manifest should be signed.');
$legacyVerifiedManifest = $releaseVerifier->verify($legacyManifestRaw, $legacyManifestSignature);
$assertTrue(!isset($legacyVerifiedManifest['min_mysql']), 'The verifier should continue accepting legacy MariaDB-only release manifests.');
$invalidMinimumManifest = $releaseManifest;
$invalidMinimumManifest['min_mysql'] = 'mysql-latest';
$invalidMinimumRaw = json_encode($invalidMinimumManifest, JSON_THROW_ON_ERROR);
$invalidMinimumSignature = '';
$assertTrue(openssl_sign($invalidMinimumRaw, $invalidMinimumSignature, $releaseKey, OPENSSL_ALGO_SHA256), 'The invalid-minimum test manifest should be signed.');
$invalidMinimumRejected = false;
try {
    $releaseVerifier->verify($invalidMinimumRaw, $invalidMinimumSignature);
} catch (HttpException $error) {
    $invalidMinimumRejected = $error->errorCode === 'release_manifest_invalid';
}
$assertTrue($invalidMinimumRejected, 'The verifier should reject an invalid minimum MySQL version.');
$invalidSignatureRejected = false;
try {
    $releaseVerifier->verify($releaseManifestRaw, str_repeat('x', strlen($releaseSignature)));
} catch (HttpException $error) {
    $invalidSignatureRejected = $error->errorCode === 'release_signature_invalid';
}
$assertTrue($invalidSignatureRejected, 'The verifier should reject an invalid manifest signature.');
$untrustedUrlRejected = false;
try {
    $releaseHttp->assertAllowedUrl('https://attacker.example/payload.zip');
} catch (HttpException $error) {
    $untrustedUrlRejected = $error->errorCode === 'release_url_not_allowed';
}
$assertTrue($untrustedUrlRejected, 'The release transport should reject untrusted hosts.');
$invalidReleaseManifest = $releaseManifest;
$invalidReleaseManifest['min_php'] = 'latest';
$invalidReleaseManifestRaw = json_encode($invalidReleaseManifest, JSON_THROW_ON_ERROR);
$invalidReleaseSignature = '';
$assertTrue(openssl_sign($invalidReleaseManifestRaw, $invalidReleaseSignature, $releaseKey, OPENSSL_ALGO_SHA256), 'An invalid test manifest should still be signable.');
$invalidReleaseManifestRejected = false;
try {
    $releaseVerifier->verify($invalidReleaseManifestRaw, $invalidReleaseSignature);
} catch (HttpException $error) {
    $invalidReleaseManifestRejected = $error->errorCode === 'release_manifest_invalid';
}
$assertTrue($invalidReleaseManifestRejected, 'A signed manifest with invalid runtime constraints must be rejected.');
unlink($releasePublicKeyPath);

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
$systemUnauthorized = $authKernel->handle(new Request('GET', '/api/v1/admin/system'));
$assertSame(401, $systemUnauthorized->status, 'System status should reject anonymous users');
$logsUnauthorized = $authKernel->handle(new Request('GET', '/api/v1/admin/logs', [], [], null, [], [], 'logs-test-request-id'));
$assertSame(401, $logsUnauthorized->status, 'Application logs should require an administrator session');
$logsUnauthorizedPayload = json_decode($logsUnauthorized->body, true, 32, JSON_THROW_ON_ERROR);
$assertSame('logs-test-request-id', $logsUnauthorizedPayload['meta']['request_id'] ?? null, 'API error responses should retain the originating request ID.');
$assertSame('logs-test-request-id', $logsUnauthorized->headers['X-Request-ID'] ?? null, 'API responses should expose the same request ID in a response header.');
$logDownloadUnauthorized = $authKernel->handle(new Request('GET', '/api/v1/admin/logs/app.log/download'));
$assertSame(401, $logDownloadUnauthorized->status, 'Log downloads should require an administrator session');
$updateCheckUnauthorized = $authKernel->handle(new Request('POST', '/api/v1/admin/system/update/check'));
$assertSame(401, $updateCheckUnauthorized->status, 'Update checks should reject anonymous users');
$updateStageUnauthorized = $authKernel->handle(new Request('POST', '/api/v1/admin/system/update/stage'));
$assertSame(401, $updateStageUnauthorized->status, 'Update staging should reject anonymous users');
$updateInstallUnauthorized = $authKernel->handle(new Request('POST', '/api/v1/admin/system/update/install'));
$assertSame(401, $updateInstallUnauthorized->status, 'Update installation should reject anonymous users');
$updateRollbackUnauthorized = $authKernel->handle(new Request('POST', '/api/v1/admin/system/update/rollback'));
$assertSame(401, $updateRollbackUnauthorized->status, 'Update rollback should reject anonymous users');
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
    $validator->category(['name_fa' => "\xC3\x28", 'name_en' => 'Invalid UTF-8']);
    throw new RuntimeException('Category text with malformed UTF-8 should be rejected.');
} catch (HttpException $error) {
    $assertSame('invalid_text', $error->errorCode, 'Malformed UTF-8 in text fields should return a validation error, not a JSON encoding exception.');
}
try {
    $validator->settings(['design' => ['colors' => ['accent' => "\xC3\x28"]]]);
    throw new RuntimeException('Design settings with malformed UTF-8 should be rejected.');
} catch (HttpException $error) {
    $assertSame('invalid_design_settings', $error->errorCode, 'Malformed UTF-8 in design settings should return a validation error.');
}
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

$updaterConfig = new Config(['updater' => [
    'allowed_hosts' => ['github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'],
    'max_archive_bytes' => 1_000_000,
    'max_archive_uncompressed_bytes' => 16_384,
    'max_archive_entries' => 30,
]]);
$releaseHttp->assertAllowedUrl('https://github.com/example/repo/releases/download/v1.2.4/update.zip');
$assertTrue(true, 'HTTPS release URL on an allowlisted host should be accepted');
foreach ([
    'http://github.com/example/repo/update.zip' => 'Non-HTTPS release URLs must be rejected',
    'https://attacker.example/update.zip' => 'Untrusted release hosts must be rejected',
    'https://user@github.com/example/repo/update.zip' => 'Release URLs containing credentials must be rejected',
    'https://github.com/example/repo/%2e%2e/private.zip' => 'Encoded path traversal in release URLs must be rejected',
] as $url => $message) {
    try {
        $releaseHttp->assertAllowedUrl($url);
        $assertTrue(false, $message);
    } catch (HttpException $error) {
        $assertSame('release_url_not_allowed', $error->errorCode, $message);
    }
}

$updaterTemp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hayat-updater-test-' . bin2hex(random_bytes(6));
if (!mkdir($updaterTemp, 0700, true)) {
    throw new RuntimeException('Could not create the updater test directory.');
}
$archiveValidator = new UpdateArchiveValidator($updaterConfig);
$requiredArchiveFiles = [
    'index.html' => '<!doctype html><title>Hayat</title>',
    'api/index.php' => '<?php declare(strict_types=1);',
    'app/bootstrap.php' => '<?php return null;',
    'app/.htaccess' => 'Require all denied',
    'config/release-public.pem' => "-----BEGIN PUBLIC KEY-----\nTEST\n-----END PUBLIC KEY-----\n",
    'database/migrations/20261228000800_test.php' => '<?php return true;',
    'assets/app.js' => 'console.log("hayat");',
    'fonts/README.md' => 'Self-hosted fonts and their licenses.',
    'fonts/licenses/OFL.txt' => 'Open Font License test fixture.',
];
$createTestArchive = static function (array $entries, ?string $symlinkName = null) use ($updaterTemp): string {
    $path = $updaterTemp . DIRECTORY_SEPARATOR . 'archive-' . bin2hex(random_bytes(5)) . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create a ZIP test archive.');
    }
    foreach ($entries as $name => $contents) {
        $zip->addFromString((string) $name, (string) $contents);
    }
    if ($symlinkName !== null) {
        $zip->setExternalAttributesName($symlinkName, ZipArchive::OPSYS_UNIX, 0120777 << 16);
    }
    $zip->close();
    return $path;
};

$validArchivePath = $createTestArchive($requiredArchiveFiles);
$archiveStats = $archiveValidator->validate($validArchivePath);
$assertSame(count($requiredArchiveFiles), $archiveStats['entries'], 'A complete update archive should pass validation');
$assertTrue($archiveStats['uncompressed_bytes'] > 0, 'Archive validation should report the expanded byte size');

$unsafeArchives = [
    [$createTestArchive([...$requiredArchiveFiles, '../outside.php' => '<?php echo 1;']), 'ZIP path traversal must be rejected', 'update_archive_path_invalid'],
    [$createTestArchive([...$requiredArchiveFiles, '.env' => 'SECRET=value']), 'Files outside the update allowlist must be rejected', 'update_archive_path_invalid'],
    [$createTestArchive([...$requiredArchiveFiles, 'assets/APP.js' => 'duplicate case variant']), 'Case-insensitive duplicate archive paths must be rejected', 'update_archive_path_invalid'],
    [$createTestArchive([...$requiredArchiveFiles, 'app/.git/config' => 'unsafe metadata']), 'Hidden repository metadata must be rejected', 'update_archive_path_invalid'],
    [$createTestArchive([...$requiredArchiveFiles, 'assets/escape' => '../outside',], 'assets/escape'), 'Symbolic links in update archives must be rejected', 'update_archive_link_invalid'],
    [$createTestArchive([...$requiredArchiveFiles, 'assets/large.js' => str_repeat('x', 20_000)]), 'Oversized expanded archives must be rejected', 'update_archive_uncompressed_too_large'],
];
foreach ($unsafeArchives as [$archivePath, $message, $expectedCode]) {
    try {
        $archiveValidator->validate($archivePath);
        $assertTrue(false, $message);
    } catch (HttpException $error) {
        $assertSame($expectedCode, $error->errorCode, $message);
    }
}

$crypto = new BackupCrypto(new Config(['backup' => ['pbkdf2_iterations' => 100000, 'max_archive_bytes' => 1_000_000]]));
$plainBackupPath = $updaterTemp . DIRECTORY_SEPARATOR . 'backup-payload.zip';
$encryptedBackupPath = $updaterTemp . DIRECTORY_SEPARATOR . 'backup-payload.hpb';
$decryptedBackupPath = $updaterTemp . DIRECTORY_SEPARATOR . 'backup-payload-restored.zip';
$backupPayload = random_bytes(180_013);
file_put_contents($plainBackupPath, $backupPayload);
$encryptedMetadata = $crypto->encryptFile($plainBackupPath, $encryptedBackupPath, 'correct horse battery staple');
$assertTrue($encryptedMetadata['bytes'] > strlen($backupPayload), 'Encrypted backup should include an authenticated header');
$decryptedMetadata = $crypto->decryptFile($encryptedBackupPath, $decryptedBackupPath, 'correct horse battery staple');
$assertSame(hash('sha256', $backupPayload), $decryptedMetadata['sha256'], 'Backup encryption/decryption should preserve payload bytes');
$assertSame($backupPayload, file_get_contents($decryptedBackupPath), 'Backup encryption should support payloads larger than one stream chunk');

$wrongPassphraseRejected = false;
try {
    $crypto->decryptFile($encryptedBackupPath, $updaterTemp . DIRECTORY_SEPARATOR . 'wrong-passphrase.zip', 'incorrect horse battery staple');
} catch (RuntimeException) {
    $wrongPassphraseRejected = true;
}
$assertTrue($wrongPassphraseRejected, 'An incorrect backup passphrase must fail before decryption');

$tamperedBackupPath = $updaterTemp . DIRECTORY_SEPARATOR . 'backup-payload-tampered.hpb';
copy($encryptedBackupPath, $tamperedBackupPath);
$tamperHandle = fopen($tamperedBackupPath, 'r+b');
fseek($tamperHandle, -1, SEEK_END);
$lastByte = fread($tamperHandle, 1);
fseek($tamperHandle, -1, SEEK_END);
fwrite($tamperHandle, chr(ord($lastByte) ^ 0x01));
fclose($tamperHandle);
$tamperRejected = false;
try {
    $crypto->decryptFile($tamperedBackupPath, $updaterTemp . DIRECTORY_SEPARATOR . 'tampered-output.zip', 'correct horse battery staple');
} catch (RuntimeException) {
    $tamperRejected = true;
}
$assertTrue($tamperRejected, 'A modified encrypted backup must fail HMAC verification');

foreach (glob($updaterTemp . DIRECTORY_SEPARATOR . '*') ?: [] as $temporaryPath) {
    if (is_file($temporaryPath)) {
        unlink($temporaryPath);
    }
}
rmdir($updaterTemp);

fwrite(STDOUT, sprintf("PASS: %d backend assertions\n", $assertions));
