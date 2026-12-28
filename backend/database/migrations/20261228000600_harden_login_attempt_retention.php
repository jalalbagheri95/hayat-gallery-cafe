<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        $check = $connection->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :table_name AND index_name = :index_name',
        );
        $check->execute(['table_name' => 'auth_login_attempts', 'index_name' => 'auth_login_attempts_updated_idx']);
        if ((int) $check->fetchColumn() === 0) {
            $connection->exec('ALTER TABLE auth_login_attempts ADD KEY auth_login_attempts_updated_idx (updated_at)');
        }
        $connection->exec('UPDATE system_state SET schema_version = 6 WHERE id = 1');
    }
};
