<?php

declare(strict_types=1);

use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Kernel;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Security\SecurityHeaders;

$bootstrapCandidates = [
    dirname(__DIR__, 2) . '/app/bootstrap.php', // Repository layout: backend/public/api/index.php
    dirname(__DIR__) . '/app/bootstrap.php',    // Installed layout: public_html/api/index.php
];
$bootstrapFile = null;
foreach ($bootstrapCandidates as $candidate) {
    if (is_file($candidate)) {
        $bootstrapFile = $candidate;
        break;
    }
}
if ($bootstrapFile === null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"data":null,"meta":{},"error":{"code":"bootstrap_missing","message":"Application bootstrap is missing.","details":null}}';
    exit;
}

$requestId = bin2hex(random_bytes(12));
$logDirectory = dirname($bootstrapFile, 2) . '/storage/logs';
if (!is_dir($logDirectory)) {
    @mkdir($logDirectory, 0750, true);
}
if (is_dir($logDirectory) && is_writable($logDirectory)) {
    ini_set('log_errors', '1');
    ini_set('display_errors', '0');
    ini_set('error_log', $logDirectory . '/php-error.log');
}
error_reporting(E_ALL);

try {
    /** @var Hayat\Core\Config\Config $config */
    $config = require $bootstrapFile;
    Hayat\Core\Logging\Logger::setRequestContext(
        $requestId,
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'),
    );
    $request = Request::fromGlobals(
        (int) $config->get('app.max_request_bytes', 2_097_152),
        (int) $config->get('app.max_upload_request_bytes', 62_914_560),
        $requestId,
    );
    (new Kernel($config))->handle($request)->send();
} catch (HttpException $error) {
    Hayat\Core\Logging\Logger::setRequestContext($requestId, $_SERVER['REQUEST_METHOD'] ?? 'GET', (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
    Response::json([
        'data' => null,
        'meta' => ['request_id' => $requestId],
        'error' => [
            'code' => $error->errorCode,
            'message' => $error->getMessage(),
            'details' => $error->details === [] ? null : $error->details,
        ],
    ], $error->status)->withHeaders(SecurityHeaders::forCurrentRequest())->send();
} catch (Throwable $error) {
    if (class_exists(Hayat\Core\Logging\Logger::class)) {
        Hayat\Core\Logging\Logger::setRequestContext($requestId, $_SERVER['REQUEST_METHOD'] ?? 'GET', (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
        Hayat\Core\Logging\Logger::error('API bootstrap or request initialization failed.', [
            'exception' => $error::class,
            'message' => $error->getMessage(),
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ]);
    }
    error_log(sprintf('[hayat-api] request_id=%s bootstrap/request failure (%s)', $requestId, $error::class));
    Response::json([
        'data' => null,
        'meta' => ['request_id' => $requestId],
        'error' => ['code' => 'internal_server_error', 'message' => 'An unexpected server error occurred.', 'details' => null],
    ], 500)->withHeaders(SecurityHeaders::forCurrentRequest())->send();
}
