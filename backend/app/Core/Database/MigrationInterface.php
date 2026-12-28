<?php

declare(strict_types=1);

namespace Hayat\Core\Database;

use PDO;

interface MigrationInterface
{
    public function up(PDO $connection): void;
}
