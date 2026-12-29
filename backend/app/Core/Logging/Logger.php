<?php

declare(strict_types=1);

namespace Hayat\Core\Logging;

use Hayat\Core\Config\Config;

/** File logger and private log-file manager, adapted from github-home/config/logger.php. */
final class Logger
{
    private const FILES = ['app.log', 'php-error.log'];
    private static string $directory = '';
    private static int $maxFileBytes = 5_242_880;
    private static array $requestContext = [];

    public static function configure(Config $config): void
    {
        $directory = $config->get('logging.directory');
        if (!is_string($directory) || trim($directory) === '') {
            $directory = rtrim((string) $config->get('paths.app_root', dirname(__DIR__, 3)), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        }
        self::$directory = rtrim($directory, DIRECTORY_SEPARATOR);
        self::$maxFileBytes = max(262_144, min((int) $config->get('logging.max_file_bytes', 5_242_880), 52_428_800));

        if (!is_dir(self::$directory)) {
            @mkdir(self::$directory, 0750, true);
        }
        foreach (self::FILES as $file) {
            $path = self::path($file);
            if (!is_file($path)) {
                @touch($path);
                @chmod($path, 0640);
            }
        }
        self::rotateIfNeeded();
        ini_set('log_errors', '1');
        ini_set('display_errors', '0');
        if (is_dir(self::$directory) && is_writable(self::$directory)) {
            ini_set('error_log', self::path('php-error.log'));
        }
    }

    public static function setRequestContext(string $requestId, string $method = '', string $path = ''): void
    {
        self::$requestContext = array_filter([
            'request_id' => $requestId,
            'method' => $method !== '' ? strtoupper($method) : null,
            'path' => $path !== '' ? $path : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    public static function write(string $level, string $message, array $context = []): void
    {
        if (self::$directory === '') {
            return;
        }
        $path = self::path('app.log');
        if (is_file($path) && (int) @filesize($path) >= self::$maxFileBytes) {
            self::rotateIfNeeded();
        }

        $safeContext = self::sanitize(array_replace(self::$requestContext, $context));
        $safeMessage = substr(self::redactString($message), 0, 4000);
        $line = sprintf(
            "[%s] %s: %s%s\n",
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $safeMessage,
            $safeContext !== [] ? ' | ' . json_encode($safeContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : '',
        );
        @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
        @chmod($path, 0640);
    }

    public static function rotateIfNeeded(): void
    {
        foreach (self::FILES as $name) {
            $path = self::path($name);
            if (!is_file($path) || (int) @filesize($path) < self::$maxFileBytes) {
                continue;
            }
            $archive = $path . '.1';
            @unlink($archive);
            if (@rename($path, $archive)) {
                @touch($path);
                @chmod($path, 0640);
                @chmod($archive, 0640);
            }
        }
    }

    /** @return list<array{file:string,size:int,modified_at:?int,exists:bool,readable:bool}> */
    public static function files(): array
    {
        $result = [];
        foreach (['app.log', 'app.log.1', 'php-error.log', 'php-error.log.1'] as $name) {
            $path = self::path($name);
            $exists = is_file($path);
            $result[] = [
                'file' => $name,
                'size' => $exists ? (int) @filesize($path) : 0,
                'modified_at' => $exists ? (@filemtime($path) ?: null) : null,
                'exists' => $exists,
                'readable' => $exists && is_readable($path),
            ];
        }
        return $result;
    }

    public static function tail(string $fileName, int $lines = 300): string
    {
        $path = self::path($fileName);
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        $limit = max(1, min($lines, 500));
        fseek($handle, 0, SEEK_END);
        $position = (int) ftell($handle);
        $buffer = '';
        $lineCount = 0;
        while ($position > 0 && $lineCount <= $limit) {
            $readSize = min(4096, $position);
            $position -= $readSize;
            fseek($handle, $position);
            $chunk = fread($handle, $readSize);
            if (!is_string($chunk)) {
                break;
            }
            $buffer = $chunk . $buffer;
            $lineCount = substr_count($buffer, "\n");
        }
        fclose($handle);
        $entries = preg_split('/\r?\n/', trim($buffer)) ?: [];
        return implode("\n", array_slice($entries, -$limit));
    }

    public static function clear(string $fileName): void
    {
        if (!in_array($fileName, self::FILES, true)) {
            throw new \InvalidArgumentException('Only active log files can be cleared.');
        }
        $path = self::path($fileName);
        if (@file_put_contents($path, '', LOCK_EX) === false) {
            throw new \RuntimeException('The selected log file could not be cleared.');
        }
        @chmod($path, 0640);
    }

    public static function pathForDownload(string $fileName): string
    {
        $path = self::path($fileName);
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('The selected log file is not available.');
        }
        return $path;
    }

    private static function path(string $fileName): string
    {
        if (!in_array($fileName, ['app.log', 'app.log.1', 'php-error.log', 'php-error.log.1'], true)) {
            throw new \InvalidArgumentException('Invalid log file.');
        }
        return self::$directory . DIRECTORY_SEPARATOR . $fileName;
    }

    private static function sanitize(mixed $value, string $key = '', int $depth = 0): mixed
    {
        if (preg_match('/password|passphrase|token|secret|authorization|cookie|session|api[_-]?key|database[_-]?url|dsn/i', $key)) {
            return '[redacted]';
        }
        if ($depth >= 6) {
            return '[maximum context depth]';
        }
        if (is_array($value)) {
            $safe = [];
            foreach (array_slice($value, 0, 50, true) as $childKey => $childValue) {
                $safe[$childKey] = self::sanitize($childValue, (string) $childKey, $depth + 1);
            }
            return $safe;
        }
        if (is_string($value)) {
            return substr(self::redactString($value), 0, 4000);
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        return '[unsupported value]';
    }

    private static function redactString(string $value): string
    {
        return (string) preg_replace(
            '/\b(password|passphrase|token|secret|authorization|cookie|session_id|api[_-]?key)\b(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;]+)/i',
            '$1$2[redacted]',
            $value,
        );
    }
}
