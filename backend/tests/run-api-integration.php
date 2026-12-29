<?php

declare(strict_types=1);

use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Http\Kernel;
use Hayat\Core\Http\Request;
use Hayat\Core\Security\SessionManager;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;
use Hayat\Modules\Menu\Infrastructure\MenuRepository;
use Hayat\Modules\Publishing\Infrastructure\RevisionRepository;

$config = require dirname(__DIR__) . '/app/bootstrap.php';
$databaseName = strtolower((string) $config->get('database.name', ''));
if (!str_contains($databaseName, 'test') || $config->get('app.environment') === 'production') {
    throw new RuntimeException('API integration tests require a non-production database whose name contains "test".');
}

$connection = DatabaseConnection::connect($config);
$schemaVersion = (int) $connection->query('SELECT schema_version FROM system_state WHERE id = 1')->fetchColumn();
if ($schemaVersion < 7) {
    throw new RuntimeException('Apply all migrations before running API integration tests.');
}
foreach (['admin_users', 'menu_categories', 'menu_products', 'menu_revisions', 'public_menu', 'media_files', 'system_updates'] as $table) {
    $count = (int) $connection->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    if ($count !== 0) {
        throw new RuntimeException(sprintf('API integration tests require an empty test database; table %s is not empty.', $table));
    }
}
$initialReleaseCount = (int) $connection->query('SELECT COUNT(*) FROM system_releases')->fetchColumn();
if ($initialReleaseCount !== 1) {
    throw new RuntimeException('API integration tests require a fresh database with exactly one initial system release record.');
}

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$expectStatus = static function (int $expected, int $actual, string $message) use ($assert): void {
    $assert($expected === $actual, sprintf('%s; expected HTTP %d, got %d.', $message, $expected, $actual));
};

$adminId = Uuid::v4();
$email = 'api-test-' . bin2hex(random_bytes(5)) . '@example.test';
$password = bin2hex(random_bytes(20));
(new AdminUserRepository($connection))->create($adminId, $email, password_hash($password, PASSWORD_DEFAULT), 'API Integration Test');

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$kernel = new Kernel($config);
$call = static function (string $method, string $path, ?array $body = null, array $headers = []) use ($kernel): array {
    if ($body !== null) {
        $headers['content-type'] = 'application/json';
    }
    $response = $kernel->handle(new Request($method, $path, $headers, [], $body));
    $payload = $response->body === '' ? [] : json_decode($response->body, true, 128, JSON_THROW_ON_ERROR);
    return [$response->status, is_array($payload) ? $payload : []];
};

try {
    [$status, $csrfResponse] = $call('GET', '/api/v1/auth/csrf');
    $expectStatus(200, $status, 'CSRF bootstrap should succeed');
    $csrf = (string) ($csrfResponse['data']['csrf_token'] ?? '');
    $assert(strlen($csrf) === 64, 'CSRF bootstrap should return a 256-bit token.');

    [$status] = $call('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    $expectStatus(403, $status, 'Login should reject a request without CSRF');

    $rateLimitedEmail = 'rate-limit-' . bin2hex(random_bytes(5)) . '@example.test';
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        [$status] = $call('POST', '/api/v1/auth/login', ['email' => $rateLimitedEmail, 'password' => 'incorrect-password'], ['x-csrf-token' => $csrf]);
        $expectStatus(401, $status, 'Invalid credentials should return a generic authentication error');
    }
    [$status, $rateLimitError] = $call('POST', '/api/v1/auth/login', ['email' => $rateLimitedEmail, 'password' => 'incorrect-password'], ['x-csrf-token' => $csrf]);
    $expectStatus(429, $status, 'Repeated invalid logins should be rate limited');
    $assert(($rateLimitError['error']['code'] ?? null) === 'login_rate_limited', 'Rate limit response should use a stable error code.');

    [$status, $login] = $call('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Administrator login should succeed');
    $assert(($login['data']['admin']['id'] ?? null) === $adminId, 'Login should return the authenticated administrator.');
    $csrf = (string) ($login['data']['csrf_token'] ?? '');

    [$status] = $call('POST', '/api/v1/auth/profile', [
        'email' => $email, 'display_name' => 'Updated Administrator', 'current_password' => $password,
    ]);
    $expectStatus(403, $status, 'Profile changes should reject requests without a CSRF token');
    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => 'csrf-test-' . bin2hex(random_bytes(4)) . '@example.test',
        'display_name' => 'CSRF Test', 'password' => 'NewAdminPassword-2026!',
    ]);
    $expectStatus(403, $status, 'Administrator creation should reject requests without a CSRF token');

    [$status] = $call('POST', '/api/v1/auth/profile', [
        'email' => $email, 'display_name' => 'Updated Administrator', 'current_password' => 'incorrect-current-password',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(422, $status, 'Profile changes should require the correct current password');
    [$status] = $call('POST', '/api/v1/auth/profile', [
        'email' => 'invalid-email', 'display_name' => 'Updated Administrator', 'current_password' => $password,
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(422, $status, 'Profile changes should reject an invalid email');
    $updatedEmail = 'updated-' . $email;
    $previousCsrf = $csrf;
    [$status, $profile] = $call('POST', '/api/v1/auth/profile', [
        'email' => $updatedEmail, 'display_name' => 'Updated Administrator', 'current_password' => $password,
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Administrator should be able to update their own profile');
    $email = $updatedEmail;
    $assert(($profile['data']['admin']['email'] ?? null) === $email, 'Profile update should return the normalized email.');
    $assert(($profile['data']['admin']['display_name'] ?? null) === 'Updated Administrator', 'Profile update should persist the display name.');
    $authRepository = new AdminUserRepository($connection);
    $assert(!$authRepository->updateProfileIfCurrentHash($adminId, 'stale-password-hash', $email, 'Stale Profile'), 'Profile updates should reject a stale password hash to avoid concurrent credential races.');
    $assert(!$authRepository->updatePasswordIfCurrentHash($adminId, 'stale-password-hash', password_hash('AnotherSecurePassword-2026!', PASSWORD_DEFAULT)), 'Password updates should reject a stale password hash to avoid overwriting a concurrent password change.');
    $csrf = (string) ($profile['data']['csrf_token'] ?? '');
    [$status] = $call('POST', '/api/v1/auth/profile', [
        'email' => $email, 'display_name' => 'Stale Token Attempt', 'current_password' => $password,
    ], ['x-csrf-token' => $previousCsrf]);
    $expectStatus(403, $status, 'Profile update should rotate the CSRF token');

    [$status] = $call('POST', '/api/v1/auth/password', [
        'current_password' => 'incorrect-current-password', 'new_password' => 'NewSecurePassword-2026!',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(422, $status, 'Password change should reject an incorrect current password');
    $previousCsrf = $csrf;
    [$status, $passwordChange] = $call('POST', '/api/v1/auth/password', [
        'current_password' => $password, 'new_password' => 'NewSecurePassword-2026!',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Administrator should be able to change their password');
    $password = 'NewSecurePassword-2026!';
    $csrf = (string) ($passwordChange['data']['csrf_token'] ?? '');
    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => 'stale-token-' . bin2hex(random_bytes(4)) . '@example.test',
        'display_name' => 'Stale Token', 'password' => 'NewAdminPassword-2026!',
    ], ['x-csrf-token' => $previousCsrf]);
    $expectStatus(403, $status, 'Password change should rotate the CSRF token');

    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => 'invalid-email', 'display_name' => 'Invalid Admin', 'password' => 'short',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(422, $status, 'New administrator creation should reject invalid email');
    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => 'short-password-' . bin2hex(random_bytes(3)) . '@example.test',
        'display_name' => 'Weak Password', 'password' => '12345678901',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(422, $status, 'New administrator creation should reject passwords shorter than 12 characters');
    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => 'unicode-password-' . bin2hex(random_bytes(3)) . '@example.test',
        'display_name' => 'Unicode Password', 'password' => str_repeat('آ', 11),
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(422, $status, 'Password length should count UTF-8 characters rather than bytes');
    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => $email, 'display_name' => 'Duplicate Admin', 'password' => 'NewAdminPassword-2026!',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(409, $status, 'New administrator creation should reject duplicate email addresses');
    $newAdminEmail = 'new-admin-' . bin2hex(random_bytes(4)) . '@example.test';
    [$status, $createdAdmin] = $call('POST', '/api/v1/auth/admins', [
        'email' => $newAdminEmail, 'display_name' => 'Second Administrator', 'password' => 'NewAdminPassword-2026!',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(201, $status, 'Authenticated administrator should be able to create another administrator');
    $assert(($createdAdmin['data']['admin']['email'] ?? null) === $newAdminEmail, 'New administrator should be returned without password data.');
    $assert(!isset($createdAdmin['data']['admin']['password_hash']), 'Administrator creation must never expose a password hash.');

    [$status, $system] = $call('GET', '/api/v1/admin/system');
    $expectStatus(200, $status, 'System status should be available to administrators');
    $assert((int) ($system['data']['schema_version'] ?? 0) === 8, 'System status should report the current database schema version.');
    [$status, $installedReleases] = $call('GET', '/api/v1/admin/system/releases');
    $expectStatus(200, $status, 'Installed release history should be available');
    $assert(count($installedReleases['data'] ?? []) === 1, 'A fresh installation should record its initial release.');
    $assert((int) ($installedReleases['data'][0]['schema_version'] ?? 0) === 8, 'The initial installed release should record the final schema version.');
    [$status, $backupList] = $call('GET', '/api/v1/admin/backups');
    $expectStatus(200, $status, 'Authenticated administrators should be able to list backup records.');
    $assert(is_array($backupList['data'] ?? null), 'Backup history should return an array.');

    [$status, $logListing] = $call('GET', '/api/v1/admin/logs');
    $expectStatus(200, $status, 'Authenticated administrators should be able to list application logs.');
    $logNames = array_column($logListing['data']['files'] ?? [], 'file');
    $assert(in_array('app.log', $logNames, true) && in_array('php-error.log', $logNames, true), 'Log listing should expose the application and PHP error logs.');
    [$status, $applicationLog] = $call('GET', '/api/v1/admin/logs/app.log');
    $expectStatus(200, $status, 'Authenticated administrators should be able to read the application log.');
    $assert(is_string($applicationLog['data']['content'] ?? null), 'Log viewer should return a text tail.');
    [$status] = $call('GET', '/api/v1/admin/logs/app.log/download');
    $expectStatus(200, $status, 'Authenticated administrators should be able to download the application log.');
    [$status] = $call('GET', '/api/v1/admin/logs/../../config/local.php');
    $expectStatus(404, $status, 'Log viewer must reject paths outside its fixed file allowlist.');
    [$status] = $call('POST', '/api/v1/admin/logs/app.log/clear', []);
    $expectStatus(403, $status, 'Clearing logs should require a valid CSRF token.');
    [$status, $clearedLog] = $call('POST', '/api/v1/admin/logs/app.log/clear', [], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Authenticated administrators should be able to clear an active log.');
    $assert(($clearedLog['data']['cleared'] ?? null) === 'app.log', 'Log clear response should identify the cleared file.');
    [$status, $afterClearLog] = $call('GET', '/api/v1/admin/logs/app.log');
    $expectStatus(200, $status, 'Application log should remain readable after clearing.');
    $assert(str_contains((string) ($afterClearLog['data']['content'] ?? ''), 'cleared an application log'), 'Log clear action should itself be recorded for auditability.');

    [$status, $draft] = $call('GET', '/api/v1/admin/draft');
    $expectStatus(200, $status, 'Authenticated administrator should read Draft');
    $draftVersion = (int) ($draft['data']['draft_version'] ?? 0);
    $assert($draftVersion > 0, 'Draft should expose its optimistic concurrency version.');

    [$status, $category] = $call('POST', '/api/v1/admin/categories', [
        'name_fa' => 'قهوه', 'name_en' => 'Coffee', 'image_url' => null, 'image_media_id' => null,
        'sort_order' => 0, 'is_active' => true,
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(201, $status, 'Category creation should succeed');
    $categoryId = (string) ($category['data']['id'] ?? '');
    $assert(Uuid::isValid($categoryId), 'Created category should receive a server UUID.');

    $productInput = [
        'category_id' => $categoryId,
        'name_fa' => 'لاته', 'name_en' => 'Latte',
        'description_fa' => 'قهوه با شیر', 'description_en' => 'Coffee with milk',
        'price' => 125.5, 'image_url' => null, 'image_media_id' => null,
        'variants' => [['name_fa' => 'بزرگ', 'name_en' => 'Large', 'price' => 150]],
        'is_available' => true, 'is_active' => true, 'is_featured' => true, 'sort_order' => 0,
    ];
    [$status, $product] = $call('POST', '/api/v1/admin/products', $productInput, ['x-csrf-token' => $csrf]);
    $expectStatus(201, $status, 'Product creation should succeed');
    $productId = (string) ($product['data']['id'] ?? '');
    $assert(Uuid::isValid($productId), 'Created product should receive a server UUID.');

    [$status, $draft] = $call('GET', '/api/v1/admin/draft');
    $expectStatus(200, $status, 'Draft should reload after writes');
    $draftVersion = (int) $draft['data']['draft_version'];
    [$status, $published] = $call('POST', '/api/v1/admin/publish', [
        'expected_draft_version' => $draftVersion,
        'expected_revision_id' => null,
        'summary' => 'Initial publication',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(201, $status, 'First publication should succeed');
    $revisionId = (int) ($published['data']['revision_id'] ?? 0);
    $assert($revisionId > 0, 'Publish should create a revision.');

    [$status, $public] = $call('GET', '/api/v1/menu');
    $expectStatus(200, $status, 'Public menu should return the published snapshot');
    $assert(($public['data']['revision_id'] ?? null) === $revisionId, 'Public menu should identify the active revision.');
    $assert(count($public['data']['products'] ?? []) === 1, 'Public menu should contain the active product.');
    $assert(($public['data']['products'][0]['price'] ?? null) === 125.5, 'Published price should be a JSON number.');

    [$status, $history] = $call('GET', '/api/v1/admin/revisions');
    $expectStatus(200, $status, 'Revision list should be available to administrators');
    $assert(count($history['data'] ?? []) === 1, 'First publish should create exactly one revision.');
    [$status, $revision] = $call('GET', '/api/v1/admin/revisions/' . $revisionId);
    $expectStatus(200, $status, 'Revision detail should be available to administrators');
    $assert(($revision['data']['snapshot']['products'][0]['price'] ?? null) === 125.5, 'Revision should preserve the complete Draft snapshot.');

    $productInput['price'] = 200;
    [$status] = $call('PUT', '/api/v1/admin/products/' . $productId, $productInput, ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Product update should change Draft');
    [$status, $changedDraft] = $call('GET', '/api/v1/admin/draft');
    $expectStatus(200, $status, 'Changed Draft should reload');
    $changedVersion = (int) $changedDraft['data']['draft_version'];
    $assert($changedVersion > $draftVersion, 'Draft version should increase after a write.');

    [$status] = $call('POST', '/api/v1/admin/publish', [
        'expected_draft_version' => $draftVersion,
        'expected_revision_id' => $revisionId,
        'summary' => 'Stale Draft publish',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(409, $status, 'Publish should reject a stale Draft version');
    [$status] = $call('POST', '/api/v1/admin/publish', [
        'expected_draft_version' => $changedVersion,
        'expected_revision_id' => null,
        'summary' => 'Stale public revision publish',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(409, $status, 'Publish should reject a stale public revision');
    [$status, $stillPublic] = $call('GET', '/api/v1/menu');
    $expectStatus(200, $status, 'Public menu should remain readable after rejected publish');
    $assert(($stillPublic['data']['products'][0]['price'] ?? null) === 125.5, 'Draft edits must not leak into the public snapshot.');

    [$status, $restore] = $call('POST', '/api/v1/admin/revisions/' . $revisionId . '/restore', [
        'expected_draft_version' => $changedVersion,
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Revision restore should succeed');
    [$status, $restoredDraft] = $call('GET', '/api/v1/admin/draft');
    $expectStatus(200, $status, 'Restored Draft should reload');
    $assert(($restoredDraft['data']['products'][0]['price'] ?? null) === 125.5, 'Restore should replace Draft with the selected revision.');
    [$status, $stillPublished] = $call('GET', '/api/v1/menu');
    $expectStatus(200, $status, 'Public menu should remain available after restore');
    $assert(($stillPublished['data']['revision_id'] ?? null) === $revisionId, 'Restore must not publish automatically.');

    $importSnapshot = [
        'settings' => $restoredDraft['data']['settings'],
        'categories' => $restoredDraft['data']['categories'],
        'products' => $restoredDraft['data']['products'],
    ];
    $importSnapshot['categories'][0]['name_en'] = 'Coffee Imported';
    [$status, $imported] = $call('POST', '/api/v1/admin/draft/import', [
        'expected_draft_version' => (int) $restoredDraft['data']['draft_version'],
        'snapshot' => $importSnapshot,
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Draft JSON import should replace Draft atomically');
    [$status, $importedDraft] = $call('GET', '/api/v1/admin/draft');
    $expectStatus(200, $status, 'Imported Draft should reload');
    $assert(($importedDraft['data']['categories'][0]['name_en'] ?? null) === 'Coffee Imported', 'Import should preserve imported category content.');

    [$status, $republished] = $call('POST', '/api/v1/admin/publish', [
        'expected_draft_version' => (int) $importedDraft['data']['draft_version'],
        'expected_revision_id' => $revisionId,
        'summary' => 'Publish imported Draft',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(201, $status, 'Imported Draft should publish as a new revision');
    $assert((int) $republished['data']['revision_id'] > $revisionId, 'Republish should append a new revision.');

    foreach ([
        'UPDATE menu_revisions SET summary = summary WHERE id = ' . $revisionId,
        'DELETE FROM menu_revisions WHERE id = ' . $revisionId,
    ] as $immutableSql) {
        try {
            $connection->exec($immutableSql);
            $assert(false, 'Revision append-only trigger should reject UPDATE and DELETE.');
        } catch (PDOException $error) {
            $assert(str_contains(strtolower($error->getMessage()), 'immutable'), 'Revision mutation should fail with the append-only trigger.');
        }
    }

    $publicSnapshot = (new MenuRepository($connection))->publishedSnapshot();
    $revisionRows = (new RevisionRepository($connection))->list();
    $assert(($publicSnapshot['revision_id'] ?? null) === (int) $republished['data']['revision_id'], 'Published snapshot should pass its checksum and point to the latest revision.');
    $assert(count($revisionRows) === 2, 'Revision history should contain both successful publications.');

    $_SESSION['password_changed_at'] = '2000-01-01 00:00:00.000000';
    [$status] = $call('GET', '/api/v1/admin/system');
    $expectStatus(401, $status, 'A session created before a password change must be invalidated');
    [$status, $csrfResponse] = $call('GET', '/api/v1/auth/csrf');
    $expectStatus(200, $status, 'A fresh session can request a CSRF token after stale-session invalidation');
    $csrf = (string) ($csrfResponse['data']['csrf_token'] ?? '');
    [$status, $relogin] = $call('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Administrator can sign in again after stale-session invalidation');
    $csrf = (string) ($relogin['data']['csrf_token'] ?? '');
    [$status] = $call('POST', '/api/v1/auth/logout', [], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Authenticated administrator should be able to log out');

    [$status, $csrfResponse] = $call('GET', '/api/v1/auth/csrf');
    $expectStatus(200, $status, 'A fresh CSRF token should be available after logout');
    $csrf = (string) ($csrfResponse['data']['csrf_token'] ?? '');
    [$status, $newLogin] = $call('POST', '/api/v1/auth/login', [
        'email' => $newAdminEmail, 'password' => 'NewAdminPassword-2026!',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(200, $status, 'Newly created administrator should be able to sign in');
    $assert(($newLogin['data']['admin']['display_name'] ?? null) === 'Second Administrator', 'New administrator login should return the created profile.');
    $csrf = (string) ($newLogin['data']['csrf_token'] ?? '');
    $newAdminId = (string) ($newLogin['data']['admin']['id'] ?? '');
    $connection->prepare('UPDATE admin_users SET is_active = 0 WHERE id = :id')->execute(['id' => $newAdminId]);
    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => 'inactive-session-' . bin2hex(random_bytes(4)) . '@example.test',
        'display_name' => 'Inactive Session', 'password' => 'NewAdminPassword-2026!',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(401, $status, 'An inactive administrator session must not create additional administrators');
    [$status, $csrfResponse] = $call('GET', '/api/v1/auth/csrf');
    $csrf = (string) ($csrfResponse['data']['csrf_token'] ?? '');
    [$status] = $call('POST', '/api/v1/auth/admins', [
        'email' => 'unauthorized-' . bin2hex(random_bytes(4)) . '@example.test',
        'display_name' => 'Unauthorized Admin', 'password' => 'NewAdminPassword-2026!',
    ], ['x-csrf-token' => $csrf]);
    $expectStatus(401, $status, 'Unauthenticated visitors must not be able to create administrators');
} finally {
    (new SessionManager($config))->destroy();
}

fwrite(STDOUT, sprintf("PASS: %d API integration assertions\n", $assertions));
