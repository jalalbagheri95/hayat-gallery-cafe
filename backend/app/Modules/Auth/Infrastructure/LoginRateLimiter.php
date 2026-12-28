<?php

declare(strict_types=1);

namespace Hayat\Modules\Auth\Infrastructure;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;
use PDO;

final class LoginRateLimiter
{
    public function __construct(
        private readonly PDO $connection,
        private readonly Config $config,
    ) {
    }

    /** @return list<string> One bucket per account and one per account/IP pair. */
    public function keys(string $email, string $ipAddress): array
    {
        $normalizedEmail = strtolower(trim($email));
        return [
            hash('sha256', "email\0" . $normalizedEmail),
            hash('sha256', "pair\0" . $normalizedEmail . "\0" . $ipAddress),
        ];
    }

    public function assertAllowed(string $key): void
    {
        $statement = $this->connection->prepare(
            'SELECT blocked_until FROM auth_login_attempts WHERE id = :id AND blocked_until IS NOT NULL AND blocked_until > UTC_TIMESTAMP(6) LIMIT 1',
        );
        $statement->execute(['id' => $key]);
        if ($statement->fetchColumn() !== false) {
            throw new HttpException(429, 'login_rate_limited', 'Too many failed login attempts. Try again later.');
        }
    }

    public function recordFailure(string $key): void
    {
        $this->connection->beginTransaction();
        try {
            $cleanup = $this->connection->prepare(
                'DELETE FROM auth_login_attempts WHERE updated_at < (UTC_TIMESTAMP(6) - INTERVAL 1 DAY) LIMIT 100',
            );
            $cleanup->execute();

            $insert = $this->connection->prepare(
                'INSERT IGNORE INTO auth_login_attempts (id, attempts, window_started_at, updated_at) VALUES (:id, 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
            );
            $insert->execute(['id' => $key]);

            $select = $this->connection->prepare(
                'SELECT attempts, window_started_at FROM auth_login_attempts WHERE id = :id FOR UPDATE',
            );
            $select->execute(['id' => $key]);
            $row = $select->fetch();
            if (!is_array($row)) {
                throw new \RuntimeException('Could not read login rate-limit state.');
            }

            $windowSeconds = max(60, (int) $this->config->get('security.login_window_seconds', 900));
            $blockSeconds = max(60, (int) $this->config->get('security.login_block_seconds', 900));
            $maxAttempts = max(1, (int) $this->config->get('security.login_max_attempts', 5));
            $windowStarted = strtotime((string) $row['window_started_at'] . ' UTC') ?: time();
            $attempts = (time() - $windowStarted) >= $windowSeconds ? 1 : ((int) $row['attempts'] + 1);
            $blockedUntil = $attempts >= $maxAttempts ? gmdate('Y-m-d H:i:s', time() + $blockSeconds) : null;

            $update = $this->connection->prepare(
                'UPDATE auth_login_attempts SET attempts = :attempts, window_started_at = :window_started_at, blocked_until = :blocked_until, updated_at = UTC_TIMESTAMP(6) WHERE id = :id',
            );
            $update->execute([
                'id' => $key,
                'attempts' => $attempts,
                'window_started_at' => $attempts === 1 ? gmdate('Y-m-d H:i:s') : (string) $row['window_started_at'],
                'blocked_until' => $blockedUntil,
            ]);
            $this->connection->commit();
        } catch (\Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    public function recordSuccess(string $key): void
    {
        $statement = $this->connection->prepare('DELETE FROM auth_login_attempts WHERE id = :id');
        $statement->execute(['id' => $key]);
    }
}
