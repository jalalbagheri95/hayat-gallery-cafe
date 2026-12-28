<?php

declare(strict_types=1);

namespace Hayat\Modules\Auth\Application;

use Hayat\Core\Http\HttpException;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;
use Hayat\Modules\Auth\Infrastructure\LoginRateLimiter;

final class AuthService
{
    public function __construct(
        private readonly AdminUserRepository $users,
        private readonly LoginRateLimiter $rateLimiter,
    ) {
    }

    /** @return array{id: string, email: string, display_name: string} */
    public function login(string $email, string $password, string $ipAddress): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190 || $password === '' || strlen($password) > 4096) {
            throw new HttpException(422, 'invalid_credentials_format', 'Enter a valid email address and password.');
        }

        $keys = $this->rateLimiter->keys($email, $ipAddress);
        foreach ($keys as $key) {
            $this->rateLimiter->assertAllowed($key);
        }
        $user = $this->users->findByEmail($email);

        if ($user === null || (int) $user['is_active'] !== 1 || !password_verify($password, (string) $user['password_hash'])) {
            foreach ($keys as $key) {
                $this->rateLimiter->recordFailure($key);
            }
            throw new HttpException(401, 'invalid_credentials', 'Email or password is incorrect.');
        }

        foreach ($keys as $key) {
            $this->rateLimiter->recordSuccess($key);
        }
        if (password_needs_rehash((string) $user['password_hash'], self::passwordAlgorithm())) {
            $this->users->updatePassword((string) $user['id'], password_hash($password, self::passwordAlgorithm()));
        }
        $this->users->touchLogin((string) $user['id']);

        return [
            'id' => (string) $user['id'],
            'email' => (string) $user['email'],
            'display_name' => (string) ($user['display_name'] ?? ''),
        ];
    }

    /** @return array<string, mixed>|null */
    public function currentAdmin(string $id): ?array
    {
        $user = $this->users->findById($id);
        if ($user === null || (int) $user['is_active'] !== 1) {
            return null;
        }

        unset($user['is_active']);
        return $user;
    }

    public function changePassword(string $id, string $currentPassword, string $newPassword): void
    {
        if (strlen($newPassword) < 12 || strlen($newPassword) > 4096) {
            throw new HttpException(422, 'weak_password', 'The new password must contain at least 12 characters.');
        }
        $user = $this->users->findByIdForPassword($id);
        if ($user === null || !password_verify($currentPassword, (string) $user['password_hash'])) {
            throw new HttpException(422, 'current_password_invalid', 'The current password is incorrect.');
        }
        if (password_verify($newPassword, (string) $user['password_hash'])) {
            throw new HttpException(422, 'password_unchanged', 'Choose a different password.');
        }

        $this->users->updatePassword($id, password_hash($newPassword, self::passwordAlgorithm()));
    }

    private static function passwordAlgorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }
}
