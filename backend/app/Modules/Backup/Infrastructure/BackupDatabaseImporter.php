<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Infrastructure;

use Hayat\Core\Database\DatabasePlatform;
use PDO;
use RuntimeException;

final class BackupDatabaseImporter
{
    /** @return array{table_count: int, row_count: int} */
    public function restore(PDO $connection, string $databaseDirectory): array
    {
        $schemaPath = $databaseDirectory . DIRECTORY_SEPARATOR . 'schema.json';
        $raw = @file_get_contents($schemaPath);
        if (!is_string($raw) || $raw === '' || strlen($raw) > 16 * 1024 * 1024) {
            throw new RuntimeException('The backup database schema metadata is missing or too large.');
        }
        try {
            $schema = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('The backup database schema metadata is invalid.');
        }
        if (!is_array($schema) || ($schema['format_version'] ?? null) !== 1
            || !is_array($schema['tables'] ?? null) || !is_array($schema['views'] ?? null) || !is_array($schema['triggers'] ?? null)
        ) {
            throw new RuntimeException('The backup database schema format is not supported.');
        }

        $currentDatabase = DatabasePlatform::detect($connection);
        $sourceDatabase = $schema['database'] ?? null;
        if (!is_array($sourceDatabase)) {
            if ($currentDatabase->engine !== 'mariadb') {
                throw new RuntimeException('This legacy backup does not identify its database engine and cannot be safely restored to MySQL.');
            }
        } else {
            if (!in_array($sourceDatabase['engine'] ?? null, ['mariadb', 'mysql'], true)
                || !is_string($sourceDatabase['version'] ?? null)
                || !preg_match('/^\d+\.\d+\.\d+$/', $sourceDatabase['version'])
            ) {
                throw new RuntimeException('The backup database engine metadata is invalid.');
            }
            if ($sourceDatabase['engine'] !== $currentDatabase->engine) {
                throw new RuntimeException(sprintf(
                    'This backup was created on %s and cannot be restored to %s. Restore it to the same database engine.',
                    $sourceDatabase['engine'],
                    $currentDatabase->engine,
                ));
            }
        }

        $tables = $schema['tables'];
        $views = $schema['views'];
        $triggers = $schema['triggers'];
        foreach ($tables as $table) $this->validateTableMetadata($table);
        foreach ($views as $view) $this->validateObjectMetadata($view, 'VIEW');
        foreach ($triggers as $trigger) {
            if (!is_array($trigger) || !is_string($trigger['name'] ?? null) || !is_string($trigger['table'] ?? null) || !is_string($trigger['create_sql'] ?? null)) {
                throw new RuntimeException('The backup contains invalid trigger metadata.');
            }
            $this->assertIdentifier($trigger['name']);
            $this->assertIdentifier($trigger['table']);
            if (!preg_match('/^\s*CREATE\b.*\bTRIGGER\s+`?' . preg_quote($trigger['name'], '/') . '`?\b/is', $trigger['create_sql'])) {
                throw new RuntimeException('The backup contains an invalid trigger definition.');
            }
        }

        $connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($connection->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC) as $trigger) {
                $name = (string) ($trigger['Trigger'] ?? '');
                $this->assertIdentifier($name);
                $connection->exec('DROP TRIGGER IF EXISTS `' . $name . '`');
            }
            foreach ($connection->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_NUM) as $object) {
                $name = (string) ($object[0] ?? '');
                $this->assertIdentifier($name);
                $connection->exec('DROP VIEW IF EXISTS `' . $name . '`');
            }
            foreach ($connection->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $object) {
                $name = (string) ($object[0] ?? '');
                $this->assertIdentifier($name);
                $connection->exec('DROP TABLE IF EXISTS `' . $name . '`');
            }

            foreach ($tables as $table) {
                $connection->exec($table['create_sql']);
            }

            $rowCount = 0;
            foreach ($tables as $table) {
                $columns = $table['columns'];
                $quotedColumns = implode(', ', array_map(static fn (string $column): string => '`' . $column . '`', $columns));
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $insert = $connection->prepare('INSERT INTO `' . $table['name'] . '` (' . $quotedColumns . ') VALUES (' . $placeholders . ')');
                $dataPath = $databaseDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $table['data_file']);
                $input = @fopen($dataPath, 'rb');
                if ($input === false) throw new RuntimeException('A database table data file is missing.');
                $tableRows = 0;
                try {
                    while (($line = fgets($input)) !== false) {
                        if (trim($line) === '') continue;
                        try {
                            $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                        } catch (\JsonException) {
                            throw new RuntimeException('A database table data row is invalid.');
                        }
                        if (!is_array($row) || array_keys($row) !== $columns) {
                            throw new RuntimeException('A database table data row does not match its schema.');
                        }
                        $values = [];
                        foreach ($columns as $column) {
                            $value = $row[$column];
                            if (is_array($value) && array_keys($value) === ['__hpb_binary__'] && is_string($value['__hpb_binary__'])) {
                                $decoded = base64_decode($value['__hpb_binary__'], true);
                                if (!is_string($decoded)) throw new RuntimeException('A binary database value is invalid.');
                                $value = $decoded;
                            } elseif (is_array($value)) {
                                throw new RuntimeException('A database value has an unsupported structure.');
                            }
                            $values[] = $value;
                        }
                        $insert->execute($values);
                        $tableRows++;
                    }
                } finally {
                    fclose($input);
                }
                if ($tableRows !== (int) $table['row_count']) {
                    throw new RuntimeException('A database table row count does not match the backup manifest.');
                }
                $rowCount += $tableRows;
            }

            foreach ($views as $view) $connection->exec($view['create_sql']);
            foreach ($triggers as $trigger) $connection->exec($trigger['create_sql']);
            $connection->exec('SET FOREIGN_KEY_CHECKS = 1');

            return ['table_count' => count($tables), 'row_count' => $rowCount];
        } catch (\Throwable $error) {
            try { $connection->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (\Throwable) { }
            throw $error;
        }
    }

    private function validateTableMetadata(mixed $table): void
    {
        if (!is_array($table) || !is_string($table['name'] ?? null) || !is_string($table['create_sql'] ?? null)
            || !is_array($table['columns'] ?? null) || $table['columns'] === []
            || !is_string($table['data_file'] ?? null) || !preg_match('/^data\/[A-Za-z0-9_]+\.jsonl$/', $table['data_file'])
            || !is_int($table['row_count'] ?? null) || $table['row_count'] < 0
        ) {
            throw new RuntimeException('The backup contains invalid table metadata.');
        }
        $this->assertIdentifier($table['name']);
        if (!preg_match('/^\s*CREATE\s+TABLE\s+`?' . preg_quote($table['name'], '/') . '`?\s*\(/i', $table['create_sql'])) {
            throw new RuntimeException('The backup contains an invalid table definition.');
        }
        foreach ($table['columns'] as $column) {
            if (!is_string($column)) throw new RuntimeException('The backup contains an invalid column name.');
            $this->assertIdentifier($column);
        }
        if (count(array_unique($table['columns'])) !== count($table['columns'])) {
            throw new RuntimeException('The backup contains duplicate column names.');
        }
    }

    private function validateObjectMetadata(mixed $object, string $type): void
    {
        if (!is_array($object) || !is_string($object['name'] ?? null) || !is_string($object['create_sql'] ?? null)) {
            throw new RuntimeException('The backup contains invalid database object metadata.');
        }
        $this->assertIdentifier($object['name']);
        if (!preg_match('/^\s*CREATE\b.*\b' . $type . '\s+`?' . preg_quote($object['name'], '/') . '`?\b/is', $object['create_sql'])) {
            throw new RuntimeException('The backup contains an invalid database object definition.');
        }
    }

    private function assertIdentifier(string $identifier): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $identifier)) {
            throw new RuntimeException('The backup contains an unsupported database identifier.');
        }
    }
}
