<?php

declare(strict_types=1);

namespace Hayat\Modules\Auth\Infrastructure;

use PDO;

final class AdminUserRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT id, email, password_hash, display_name, is_active FROM admin_users WHERE email = :email LIMIT 1',
        );
        $statement->execute(['email' => $email]);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findById(string $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT id, email, display_name, is_active, last_login_at, created_at FROM admin_users WHERE id = :id LIMIT 1',
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findByIdForPassword(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT id, password_hash, is_active FROM admin_users WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return is_array($row) && (int) $row['is_active'] === 1 ? $row : null;
    }

    public function updatePassword(string $id, string $passwordHash): void
    {
        $statement = $this->connection->prepare(
            'UPDATE admin_users SET password_hash = :password_hash, password_changed_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6) WHERE id = :id',
        );
        $statement->execute(['id' => $id, 'password_hash' => $passwordHash]);
    }

    public function touchLogin(string $id): void
    {
        $statement = $this->connection->prepare('UPDATE admin_users SET last_login_at = UTC_TIMESTAMP(6) WHERE id = :id');
        $statement->execute(['id' => $id]);
    }

    public function create(string $id, string $email, string $passwordHash, string $displayName): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO admin_users (id, email, password_hash, display_name, is_active, created_at, updated_at) VALUES (:id, :email, :password_hash, :display_name, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
        );
        $statement->execute([
            'id' => $id,
            'email' => $email,
            'password_hash' => $passwordHash,
            'display_name' => $displayName,
        ]);
    }
}
