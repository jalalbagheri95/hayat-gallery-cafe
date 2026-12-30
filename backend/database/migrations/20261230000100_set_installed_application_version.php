<?php

declare(strict_types=1);

use Hayat\Core\Database\MigrationInterface;

return new class implements MigrationInterface {
    public function up(\PDO $connection): void
    {
        // v1.2.6 is the first application release represented by this migration set.
        // Do not overwrite a version already advanced by the updater.
        $connection->exec("UPDATE system_state SET app_version = '1.2.6' WHERE id = 1 AND app_version = '1.2.3'");
    }
};
