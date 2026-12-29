<?php

declare(strict_types=1);

namespace Hayat\Modules\Auth\Application;

use Hayat\Core\Http\HttpException;
use Hayat\Core\Support\Uuid;
use Hayat\Modules\Auth\Infrastructure\AdminUserRepository;
use Hayat\Modules\Auth\Infrastructure\LoginRateLimiter;

final class AuthService
{
    public function __construct(
        private readonly AdminUserRepository $users,
        private readonly LoginRateLimiter $rateLimiter,
    ) {
    }

    /** @return array{id: string, email: string, display_name: string, password_changed_at: ?string} */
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
            $this->users->updatePasswordIfCurrentHash((string) $user['id'], (string) $user['password_hash'], password_hash($password, self::passwordAlgorithm()), false);
        }

        $current = $this->users->findByIdForPassword((string) $user['id']);
        if ($current === null || !password_verify($password, (string) $current['password_hash'])) {
            throw new HttpException(401, 'invalid_credentials', 'Email or password is incorrect.');
        }
        $this->users->touchLogin((string) $user['id']);
        $current = $this->users->findByIdForPassword((string) $user['id']);
        if ($current === null || !password_verify($password, (string) $current['password_hash'])) {
            throw new HttpException(401, 'invalid_credentials', 'Email or password is incorrect.');
        }

        return [
            'id' => (string) $current['id'],
            'email' => (string) $current['email'],
            'display_name' => (string) ($current['display_name'] ?? ''),
            'password_changed_at' => is_string($current['password_changed_at'] ?? null) ? $current['password_changed_at'] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function currentAdmin(string $id): ?array
    {
        $user = $this->users->findById($id);
        if ($user === null || (int) $user['is_active'] !== 1) {
            return null;
        }

        unset($user['is_active'], $user['password_changed_at']);
        return $user;
    }

    public function changePassword(string $id, string $currentPassword, string $newPassword): ?string
    {
        if (mb_strlen($newPassword, 'UTF-8') < 12 || strlen($newPassword) > 4096) {
            throw new HttpException(422, 'weak_password', 'The new password must contain at least 12 characters.');
        }
        $user = $this->users->findByIdForPassword($id);
        if ($user === null || !password_verify($currentPassword, (string) $user['password_hash'])) {
            throw new HttpException(422, 'current_password_invalid', 'The current password is incorrect.');
        }
        if (password_verify($newPassword, (string) $user['password_hash'])) {
            throw new HttpException(422, 'password_unchanged', 'Choose a different password.');
        }

        if (!$this->users->updatePasswordIfCurrentHash($id, (string) $user['password_hash'], password_hash($newPassword, self::passwordAlgorithm()))) {
            throw new HttpException(409, 'account_changed_retry', 'The account changed during this request. Refresh and try again.');
        }

        return $this->users->passwordChangedAt($id);
    }

    /** @return array{id: string, email: string, display_name: string} */
    public function updateProfile(string $id, string $email, string $displayName, string $currentPassword): array
    {
        $email = strtolower(trim($email));
        $displayName = trim($displayName);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            throw new HttpException(422, 'invalid_email', 'Enter a valid email address.');
        }
        if ($displayName === '' || mb_strlen($displayName, 'UTF-8') > 160) {
            throw new HttpException(422, 'invalid_display_name', 'The display name must contain between 1 and 160 characters.');
        }

        $user = $this->users->findByIdForPassword($id);
        if ($user === null || !password_verify($currentPassword, (string) $user['password_hash'])) {
            throw new HttpException(422, 'current_password_invalid', 'The current password is incorrect.');
        }

        try {
            if (!$this->users->updateProfileIfCurrentHash($id, (string) $user['password_hash'], $email, $displayName)) {
                throw new HttpException(409, 'account_changed_retry', 'The account changed during this request. Refresh and try again.');
            }
        } catch (\PDOException $error) {
            if (self::isDuplicateKey($error)) {
                throw new HttpException(409, 'email_already_exists', 'An administrator with this email address already exists.');
            }
            throw $error;
        }

        return ['id' => $id, 'email' => $email, 'display_name' => $displayName];
    }

    /** @return array{id: string, email: string, display_name: string} */
    public function createAdmin(string $email, string $displayName, string $password): array
    {
        $email = strtolower(trim($email));
        $displayName = trim($displayName);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            throw new HttpException(422, 'invalid_email', 'Enter a valid email address.');
        }
        if ($displayName === '' || mb_strlen($displayName, 'UTF-8') > 160) {
            throw new HttpException(422, 'invalid_display_name', 'The display name must contain between 1 and 160 characters.');
        }
        if (mb_strlen($password, 'UTF-8') < 12 || strlen($password) > 4096) {
            throw new HttpException(422, 'weak_password', 'The password must contain at least 12 characters.');
        }

        $id = Uuid::v4();
        try {
            $this->users->create($id, $email, password_hash($password, self::passwordAlgorithm()), $displayName);
        } catch (\PDOException $error) {
            if (self::isDuplicateKey($error)) {
                throw new HttpException(409, 'email_already_exists', 'An administrator with this email address already exists.');
            }
            throw $error;
        }

        return ['id' => $id, 'email' => $email, 'display_name' => $displayName];
    }

    private static function isDuplicateKey(\PDOException $error): bool
    {
        return (string) $error->getCode() === '23000' && (int) ($error->errorInfo[1] ?? 0) === 1062;
    }

    private static function passwordAlgorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }
}
