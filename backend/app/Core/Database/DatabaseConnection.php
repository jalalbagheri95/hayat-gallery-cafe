<?php

declare(strict_types=1);

namespace Hayat\Core\Database;

use Hayat\Core\Config\Config;
use PDO;

final class DatabaseConnection
{
    public static function connect(Config $config): PDO
    {
        $host = $config->requireString('database.host');
        $name = $config->requireString('database.name');
        $username = $config->requireString('database.username');
        $password = $config->get('database.password', '');
        $port = (int) $config->get('database.port', 3306);
        $charset = (string) $config->get('database.charset', 'utf8mb4');

        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            throw new \RuntimeException('The PDO MySQL extension is not available.');
        }
        if (!preg_match('/^[a-zA-Z0-9._:-]+$/', $host)) {
            throw new \RuntimeException('Database host contains unsupported characters.');
        }
        if ($port < 1 || $port > 65535) {
            throw new \RuntimeException('Database port is outside the valid range.');
        }
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new \RuntimeException('Database name contains unsupported characters.');
        }
        if (!in_array($charset, ['utf8mb4'], true)) {
            throw new \RuntimeException('Unsupported database charset.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_PERSISTENT => false,
        ];
        $initCommandAttribute = class_exists('Pdo\\Mysql') && defined('Pdo\\Mysql::ATTR_INIT_COMMAND')
            ? constant('Pdo\\Mysql::ATTR_INIT_COMMAND')
            : constant('PDO::MYSQL_ATTR_INIT_COMMAND');
        $options[$initCommandAttribute] = 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci';

        return new PDO($dsn, $username, is_string($password) ? $password : '', $options);
    }
}
