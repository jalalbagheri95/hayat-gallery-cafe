<?php

declare(strict_types=1);

namespace Hayat\Core\Security;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;

final class SessionManager
{
    private bool $started = false;

    public function __construct(private readonly Config $config)
    {
    }

    public function start(): void
    {
        $secure = $this->isHttpsRequest();
        if ($this->config->get('app.environment', 'production') === 'production' && !$secure) {
            throw new HttpException(400, 'https_required', 'HTTPS is required for administrator sessions.');
        }
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }
        if (headers_sent()) {
            throw new \RuntimeException('Session cannot start after response headers have been sent.');
        }

        $name = (string) $this->config->get('session.name', 'HAYATSESSID');
        if (!preg_match('/^[A-Z][A-Z0-9_]{5,31}$/', $name)) {
            throw new \RuntimeException('Session cookie name is invalid.');
        }

        $idleTimeout = max(60, (int) $this->config->get('session.idle_timeout', 1800));
        $absoluteTimeout = max($idleTimeout, (int) $this->config->get('session.absolute_timeout', 43200));
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.gc_maxlifetime', (string) ($absoluteTimeout + 300));
        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        if (!session_start()) {
            throw new \RuntimeException('Could not start the administrator session.');
        }
        $this->started = true;

        $now = time();
        $lastActivity = (int) ($_SESSION['last_activity'] ?? $now);
        $issuedAt = (int) ($_SESSION['issued_at'] ?? $now);
        if (($now - $lastActivity) > $idleTimeout || ($now - $issuedAt) > $absoluteTimeout) {
            $_SESSION = [];
            session_regenerate_id(true);
            $issuedAt = $now;
        }
        $_SESSION['issued_at'] = $issuedAt;
        $_SESSION['last_activity'] = $now;
        $this->ensureCsrfToken();
    }

    public function csrfToken(): string
    {
        $this->start();
        return $this->ensureCsrfToken();
    }

    public function verifyCsrf(?string $provided): void
    {
        $expected = $this->csrfToken();
        if (!is_string($provided) || $provided === '' || !hash_equals($expected, $provided)) {
            throw new HttpException(403, 'csrf_invalid', 'The security token is missing or invalid. Refresh the page and try again.');
        }
    }

    public function authenticate(string $adminId, string $email, ?string $passwordChangedAt = null): void
    {
        $this->start();
        session_regenerate_id(true);
        $_SESSION = [
            'admin_id' => $adminId,
            'admin_email' => $email,
            'password_changed_at' => $passwordChangedAt,
            'issued_at' => time(),
            'last_activity' => time(),
            'csrf_token' => bin2hex(random_bytes(32)),
        ];
    }

    public function adminId(): ?string
    {
        $this->start();
        $id = $_SESSION['admin_id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    public function passwordChangedAt(): ?string
    {
        $this->start();
        $value = $_SESSION['password_changed_at'] ?? null;
        return is_string($value) ? $value : null;
    }

    public function updatePasswordChangedAt(?string $value): void
    {
        $this->start();
        $_SESSION['password_changed_at'] = $value;
    }

    public function updateAdminEmail(string $email): void
    {
        $this->start();
        $_SESSION['admin_email'] = $email;
    }

    public function rotateSecurityToken(): string
    {
        $this->start();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        session_regenerate_id(true);
        return (string) $_SESSION['csrf_token'];
    }

    public function destroy(): void
    {
        $this->start();
        $_SESSION = [];
        $params = session_get_cookie_params();
        if (ini_get('session.use_cookies')) {
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'],
                'secure' => (bool) $params['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
        $this->started = false;
    }

    private function ensureCsrfToken(): string
    {
        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token']) || strlen($_SESSION['csrf_token']) !== 64) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    private function isHttpsRequest(): bool
    {
        return (isset($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off' && $_SERVER['HTTPS'] !== '')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }
}
