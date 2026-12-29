<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Infrastructure;

use Hayat\Core\Database\DatabasePlatform;
use PDO;
use RuntimeException;

final class BackupDatabaseExporter
{
    /** @return array{table_count: int, row_count: int, database: array{engine: string, version: string, server_version: string, version_comment: string}} */
    public function export(PDO $connection, string $targetDirectory): array
    {
        if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0700, true) && !is_dir($targetDirectory)) {
            throw new RuntimeException('Could not create the database backup directory.');
        }
        $dataDirectory = $targetDirectory . DIRECTORY_SEPARATOR . 'data';
        if (!mkdir($dataDirectory, 0700, true) && !is_dir($dataDirectory)) {
            throw new RuntimeException('Could not create the database data directory.');
        }

        $connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $connection->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            $database = DatabasePlatform::detect($connection)->toArray();
            $tables = [];
            $views = [];
            $triggers = [];
            $rowCount = 0;
            $objects = $connection->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);

            foreach ($objects as $object) {
                $name = (string) ($object[0] ?? '');
                $type = strtoupper((string) ($object[1] ?? ''));
                $this->assertIdentifier($name);
                if ($type === 'BASE TABLE') {
                    $create = $this->showCreate($connection, 'TABLE', $name);
                    $columnsStatement = $connection->query('SHOW COLUMNS FROM `' . $name . '`');
                    $columns = array_map(static fn (array $column): string => (string) $column['Field'], $columnsStatement->fetchAll());
                    foreach ($columns as $column) $this->assertIdentifier($column);

                    $dataFile = 'data/' . $name . '.jsonl';
                    $dataPath = $targetDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dataFile);
                    $output = @fopen($dataPath, 'xb');
                    if ($output === false) {
                        throw new RuntimeException('Could not create a table data backup file.');
                    }
                    $tableRows = 0;
                    try {
                        $rows = $connection->query('SELECT * FROM `' . $name . '`');
                        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                            $encoded = [];
                            foreach ($columns as $column) {
                                $value = $row[$column] ?? null;
                                if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                                    $value = ['__hpb_binary__' => base64_encode($value)];
                                }
                                $encoded[$column] = $value;
                            }
                            $line = json_encode($encoded, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                            $this->writeAll($output, $line);
                            $tableRows++;
                        }
                    } finally {
                        fclose($output);
                    }
                    $rowCount += $tableRows;
                    $tables[] = [
                        'name' => $name,
                        'create_sql' => $create,
                        'columns' => $columns,
                        'data_file' => $dataFile,
                        'row_count' => $tableRows,
                    ];
                } elseif ($type === 'VIEW') {
                    $views[] = ['name' => $name, 'create_sql' => $this->showCreate($connection, 'VIEW', $name)];
                }
            }

            $triggerRows = $connection->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($triggerRows as $triggerRow) {
                $name = (string) ($triggerRow['Trigger'] ?? '');
                $table = (string) ($triggerRow['Table'] ?? '');
                $this->assertIdentifier($name);
                $this->assertIdentifier($table);
                $triggers[] = [
                    'name' => $name,
                    'table' => $table,
                    'create_sql' => $this->showCreate($connection, 'TRIGGER', $name),
                ];
            }

            $schema = ['format_version' => 1, 'database' => $database, 'tables' => $tables, 'views' => $views, 'triggers' => $triggers];
            $schemaPath = $targetDirectory . DIRECTORY_SEPARATOR . 'schema.json';
            $this->writeFile($schemaPath, json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            $connection->commit();

            return ['table_count' => count($tables), 'row_count' => $rowCount, 'database' => $database];
        } catch (\Throwable $error) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $error;
        }
    }

    private function showCreate(PDO $connection, string $type, string $name): string
    {
        $this->assertIdentifier($name);
        $row = $connection->query('SHOW CREATE ' . $type . ' `' . $name . '`')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException(sprintf('Could not read the CREATE statement for %s.', $name));
        }
        foreach ($row as $value) {
            if (is_string($value) && preg_match('/^\s*CREATE\b/i', $value)) {
                $sql = preg_replace('/\sDEFINER=`[^`]+`@`[^`]+`/i', '', $value) ?? $value;
                return rtrim($sql, ";\r\n\t ");
            }
        }
        throw new RuntimeException(sprintf('The CREATE statement for %s was not returned by the database server.', $name));
    }

    private function assertIdentifier(string $identifier): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $identifier)) {
            throw new RuntimeException('The database contains an unsupported object identifier.');
        }
    }

    /** @param resource $stream */
    private function writeAll($stream, string $contents): void
    {
        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if (!is_int($written) || $written < 1) throw new RuntimeException('Could not write database backup data.');
            $offset += $written;
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) throw new RuntimeException('Could not create database backup metadata.');
        try {
            $this->writeAll($handle, $contents);
            fflush($handle);
        } finally {
            fclose($handle);
        }
        chmod($path, 0600);
    }
}
