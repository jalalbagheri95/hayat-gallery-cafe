<?php

declare(strict_types=1);

namespace Hayat\Modules\Auth\Http;

use Hayat\Core\Config\Config;
use Hayat\Core\Database\DatabaseConnection;
use Hayat\Core\Http\HttpException;
use Hayat\Core\Http\Request;
use Hayat\Core\Http\Response;
use Hayat\Core\Security\SessionManager;
use Hayat\Modules\Auth\Application\AuthService;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;
use Hayat\Modules\Auth\Infrastructure\LoginRateLimiter;

final class AuthController
{
    private SessionManager $sessions;
    private ?AuthService $service = null;

    public function __construct(private readonly Config $config)
    {
        $this->sessions = new SessionManager($config);
    }

    public function csrf(Request $request): Response
    {
        return Response::json([
            'data' => ['csrf_token' => $this->sessions->csrfToken()],
            'meta' => [],
            'error' => null,
        ]);
    }

    public function login(Request $request): Response
    {
        $this->sessions->start();
        $this->sessions->verifyCsrf($request->headers['x-csrf-token'] ?? null);
        $body = $request->json ?? [];
        $email = $body['email'] ?? null;
        $password = $body['password'] ?? null;
        if (!is_string($email) || !is_string($password)) {
            throw new HttpException(422, 'invalid_credentials_format', 'Email and password are required.');
        }

        $ipAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $admin = $this->service()->login($email, $password, $ipAddress);
        $this->sessions->authenticate($admin['id'], $admin['email']);

        return Response::json([
            'data' => ['admin' => $admin, 'csrf_token' => $this->sessions->csrfToken()],
            'meta' => [],
            'error' => null,
        ]);
    }

    public function me(Request $request): Response
    {
        $adminId = $this->sessions->adminId();
        if ($adminId === null) {
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }

        $admin = $this->service()->currentAdmin($adminId);
        if ($admin === null) {
            $this->sessions->destroy();
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }

        return Response::json([
            'data' => ['admin' => $admin, 'csrf_token' => $this->sessions->csrfToken()],
            'meta' => [],
            'error' => null,
        ]);
    }

    public function logout(Request $request): Response
    {
        $this->sessions->start();
        $this->sessions->verifyCsrf($request->headers['x-csrf-token'] ?? null);
        $this->sessions->destroy();

        return Response::json(['data' => ['logged_out' => true], 'meta' => [], 'error' => null]);
    }

    public function changePassword(Request $request): Response
    {
        $this->sessions->start();
        $this->sessions->verifyCsrf($request->headers['x-csrf-token'] ?? null);
        $adminId = $this->sessions->adminId();
        if ($adminId === null) {
            throw new HttpException(401, 'authentication_required', 'Administrator authentication is required.');
        }

        $body = $request->json ?? [];
        $current = $body['current_password'] ?? null;
        $next = $body['new_password'] ?? null;
        if (!is_string($current) || !is_string($next)) {
            throw new HttpException(422, 'invalid_password_payload', 'Current and new passwords are required.');
        }

        $this->service()->changePassword($adminId, $current, $next);
        $csrfToken = $this->sessions->rotateSecurityToken();

        return Response::json(['data' => ['password_changed' => true, 'csrf_token' => $csrfToken], 'meta' => [], 'error' => null]);
    }

    private function service(): AuthService
    {
        if ($this->service === null) {
            try {
                $connection = DatabaseConnection::connect($this->config);
            } catch (\Throwable) {
                throw new HttpException(503, 'database_unavailable', 'The application database is not available.');
            }
            $this->service = new AuthService(
                new AdminUserRepository($connection),
                new LoginRateLimiter($connection, $this->config),
            );
        }

        return $this->service;
    }
}
