<?php

declare(strict_types=1);

use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Kernel;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;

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

/** @var Hayat\Core\Config\Config $config */
$config = require $bootstrapFile;

try {
    $request = Request::fromGlobals(
        (int) $config->get('app.max_request_bytes', 2_097_152),
        (int) $config->get('app.max_upload_request_bytes', 62_914_560),
    );
    (new Kernel($config))->handle($request)->send();
} catch (HttpException $error) {
    Response::json([
        'data' => null,
        'meta' => ['request_id' => bin2hex(random_bytes(12))],
        'error' => [
            'code' => $error->errorCode,
            'message' => $error->getMessage(),
            'details' => $error->details === [] ? null : $error->details,
        ],
    ], $error->status)->withHeaders([
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Cache-Control' => 'no-store',
    ])->send();
} catch (Throwable $error) {
    error_log(sprintf('[hayat-api] bootstrap failure: %s', $error->getMessage()));
    Response::json([
        'data' => null,
        'meta' => ['request_id' => bin2hex(random_bytes(12))],
        'error' => ['code' => 'internal_server_error', 'message' => 'An unexpected server error occurred.', 'details' => null],
    ], 500)->withHeaders(['Cache-Control' => 'no-store'])->send();
}
