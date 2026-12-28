<?php

declare(strict_types=1);

namespace Hayat\Modules\Backup\Application;

use Hayat\Core\Config\Config;
use RuntimeException;

final class BackupCrypto
{
    private const MAGIC = 'HPB1';
    private const CHUNK_BYTES = 65_536;

    public function __construct(private readonly Config $config)
    {
    }

    /** @return array{bytes: int, sha256: string} */
    public function encryptFile(string $sourcePath, string $targetPath, string $passphrase): array
    {
        $this->assertPassphrase($passphrase);
        if (!is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('The backup source is not a regular file.');
        }
        if (file_exists($targetPath) || is_link($targetPath)) {
            throw new RuntimeException('The encrypted backup target already exists.');
        }

        $payloadSize = filesize($sourcePath);
        $maxBytes = (int) $this->config->get('backup.max_archive_bytes', 536870912);
        if (!is_int($payloadSize) || $payloadSize < 1 || $payloadSize > $maxBytes) {
            throw new RuntimeException('The backup archive size is outside the configured limit.');
        }

        $iterations = (int) $this->config->get('backup.pbkdf2_iterations', 600000);
        if ($iterations < 100000 || $iterations > 2000000) {
            throw new RuntimeException('The configured backup KDF iteration count is invalid.');
        }

        $salt = random_bytes(16);
        $iv = random_bytes(16);
        [$encryptionKey, $authenticationKey] = $this->deriveKeys($passphrase, $salt, $iterations);
        $header = [
            'format' => 'hayat-backup',
            'version' => 1,
            'cipher' => 'AES-256-CTR',
            'kdf' => 'PBKDF2-HMAC-SHA256',
            'iterations' => $iterations,
            'salt' => base64_encode($salt),
            'iv' => base64_encode($iv),
            'payload_size' => $payloadSize,
        ];
        $headerJson = json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $cipherTemporary = $targetPath . '.cipher-' . bin2hex(random_bytes(8));
        $source = fopen($sourcePath, 'rb');
        $cipherOutput = @fopen($cipherTemporary, 'xb');
        if ($source === false || $cipherOutput === false) {
            if (is_resource($source)) fclose($source);
            if (is_resource($cipherOutput)) fclose($cipherOutput);
            @unlink($cipherTemporary);
            throw new RuntimeException('Could not open the backup archive for encryption.');
        }

        $mac = hash_init('sha256', HASH_HMAC, $authenticationKey);
        hash_update($mac, $headerJson);
        $counter = $iv;
        $written = 0;
        try {
            while (!feof($source)) {
                $plain = fread($source, self::CHUNK_BYTES);
                if ($plain === false) {
                    throw new RuntimeException('Could not read the backup archive.');
                }
                if ($plain === '') {
                    if (feof($source)) break;
                    throw new RuntimeException('The backup archive read stalled.');
                }
                $cipher = openssl_encrypt($plain, 'aes-256-ctr', $encryptionKey, OPENSSL_RAW_DATA, $counter);
                if (!is_string($cipher) || strlen($cipher) !== strlen($plain)) {
                    throw new RuntimeException('Backup encryption failed.');
                }
                $this->writeAll($cipherOutput, $cipher);
                hash_update($mac, $cipher);
                $written += strlen($plain);
                if (strlen($plain) % 16 === 0) {
                    $counter = $this->incrementCounter($counter, intdiv(strlen($plain), 16));
                }
            }
            if ($written !== $payloadSize) {
                throw new RuntimeException('The backup archive changed while it was being encrypted.');
            }
            fflush($cipherOutput);
            fclose($source);
            fclose($cipherOutput);
            $source = null;
            $cipherOutput = null;

            $header['hmac'] = base64_encode(hash_final($mac, true));
            $finalHeader = json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($finalHeader) > 16384) {
                throw new RuntimeException('The encrypted backup header is too large.');
            }

            $output = @fopen($targetPath, 'xb');
            $cipherInput = fopen($cipherTemporary, 'rb');
            if ($output === false || $cipherInput === false) {
                if (is_resource($output)) fclose($output);
                if (is_resource($cipherInput)) fclose($cipherInput);
                throw new RuntimeException('Could not create the encrypted backup file.');
            }
            try {
                $this->writeAll($output, self::MAGIC . pack('N', strlen($finalHeader)) . $finalHeader);
                $this->copyStream($cipherInput, $output);
                fflush($output);
            } finally {
                fclose($cipherInput);
                fclose($output);
            }
            if (!chmod($targetPath, 0600)) {
                throw new RuntimeException('Could not set private permissions on the encrypted backup.');
            }
        } catch (\Throwable $error) {
            if (is_resource($source)) fclose($source);
            if (is_resource($cipherOutput)) fclose($cipherOutput);
            @unlink($targetPath);
            throw $error;
        } finally {
            @unlink($cipherTemporary);
        }

        $hash = hash_file('sha256', $targetPath);
        $bytes = filesize($targetPath);
        if (!is_string($hash) || !is_int($bytes)) {
            @unlink($targetPath);
            throw new RuntimeException('Could not verify the encrypted backup file.');
        }

        return ['bytes' => $bytes, 'sha256' => $hash];
    }

    /** @return array{bytes: int, sha256: string} */
    public function decryptFile(string $sourcePath, string $targetPath, string $passphrase): array
    {
        $this->assertPassphrase($passphrase);
        if (!is_file($sourcePath) || is_link($sourcePath) || file_exists($targetPath) || is_link($targetPath)) {
            throw new RuntimeException('The encrypted backup source or target is invalid.');
        }

        $source = fopen($sourcePath, 'rb');
        if ($source === false) {
            throw new RuntimeException('Could not open the encrypted backup.');
        }
        $outputCreated = false;
        try {
            if ($this->readExact($source, 4) !== self::MAGIC) {
                throw new RuntimeException('The backup file format is not supported.');
            }
            $lengthBytes = $this->readExact($source, 4);
            $headerLength = unpack('Nlength', $lengthBytes)['length'] ?? 0;
            if (!is_int($headerLength) || $headerLength < 2 || $headerLength > 16384) {
                throw new RuntimeException('The encrypted backup header is invalid.');
            }
            $headerJson = $this->readExact($source, $headerLength);
            $header = json_decode($headerJson, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($header)) {
                throw new RuntimeException('The encrypted backup header is invalid.');
            }

            $required = ['format', 'version', 'cipher', 'kdf', 'iterations', 'salt', 'iv', 'payload_size', 'hmac'];
            if (array_keys($header) !== $required
                || $header['format'] !== 'hayat-backup'
                || $header['version'] !== 1
                || $header['cipher'] !== 'AES-256-CTR'
                || $header['kdf'] !== 'PBKDF2-HMAC-SHA256'
                || !is_int($header['iterations']) || $header['iterations'] < 100000 || $header['iterations'] > 2000000
                || !is_int($header['payload_size']) || $header['payload_size'] < 1
                || !is_string($header['salt']) || !is_string($header['iv']) || !is_string($header['hmac'])
            ) {
                throw new RuntimeException('The encrypted backup header contains unsupported parameters.');
            }

            $salt = base64_decode($header['salt'], true);
            $iv = base64_decode($header['iv'], true);
            $expectedMac = base64_decode($header['hmac'], true);
            if (!is_string($salt) || strlen($salt) !== 16 || !is_string($iv) || strlen($iv) !== 16
                || !is_string($expectedMac) || strlen($expectedMac) !== 32
            ) {
                throw new RuntimeException('The encrypted backup cryptographic header is invalid.');
            }

            $maxBytes = (int) $this->config->get('backup.max_archive_bytes', 536870912);
            $sourceSize = filesize($sourcePath);
            $payloadOffset = 8 + $headerLength;
            if (!is_int($sourceSize) || $header['payload_size'] > $maxBytes || $sourceSize !== $payloadOffset + $header['payload_size']) {
                throw new RuntimeException('The encrypted backup size is invalid.');
            }

            $headerWithoutMac = [
                'format' => $header['format'],
                'version' => $header['version'],
                'cipher' => $header['cipher'],
                'kdf' => $header['kdf'],
                'iterations' => $header['iterations'],
                'salt' => $header['salt'],
                'iv' => $header['iv'],
                'payload_size' => $header['payload_size'],
            ];
            $headerWithoutMacJson = json_encode($headerWithoutMac, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            [$encryptionKey, $authenticationKey] = $this->deriveKeys($passphrase, $salt, $header['iterations']);
            $mac = hash_init('sha256', HASH_HMAC, $authenticationKey);
            hash_update($mac, $headerWithoutMacJson);

            while (!feof($source)) {
                $cipher = fread($source, self::CHUNK_BYTES);
                if ($cipher === false) {
                    throw new RuntimeException('Could not read the encrypted backup payload.');
                }
                if ($cipher === '') {
                    if (feof($source)) break;
                    throw new RuntimeException('The encrypted backup read stalled.');
                }
                hash_update($mac, $cipher);
            }
            if (!hash_equals($expectedMac, hash_final($mac, true))) {
                throw new RuntimeException('The backup passphrase is incorrect or the file has been modified.');
            }

            if (fseek($source, $payloadOffset) !== 0) {
                throw new RuntimeException('Could not seek to the encrypted backup payload.');
            }
            $output = @fopen($targetPath, 'xb');
            if ($output === false) {
                throw new RuntimeException('Could not create the decrypted backup staging file.');
            }
            $outputCreated = true;
            $counter = $iv;
            $decryptedBytes = 0;
            try {
                while (!feof($source)) {
                    $cipher = fread($source, self::CHUNK_BYTES);
                    if ($cipher === false) {
                        throw new RuntimeException('Could not read the encrypted backup payload.');
                    }
                    if ($cipher === '') {
                        if (feof($source)) break;
                        throw new RuntimeException('The encrypted backup read stalled.');
                    }
                    $plain = openssl_decrypt($cipher, 'aes-256-ctr', $encryptionKey, OPENSSL_RAW_DATA, $counter);
                    if (!is_string($plain) || strlen($plain) !== strlen($cipher)) {
                        throw new RuntimeException('Backup decryption failed.');
                    }
                    $this->writeAll($output, $plain);
                    $decryptedBytes += strlen($plain);
                    if (strlen($cipher) % 16 === 0) {
                        $counter = $this->incrementCounter($counter, intdiv(strlen($cipher), 16));
                    }
                }
                fflush($output);
            } finally {
                fclose($output);
            }

            if ($decryptedBytes !== $header['payload_size'] || !chmod($targetPath, 0600)) {
                throw new RuntimeException('The decrypted backup did not pass its size or permission check.');
            }
        } catch (\Throwable $error) {
            if ($outputCreated) @unlink($targetPath);
            throw $error;
        } finally {
            fclose($source);
        }

        $hash = hash_file('sha256', $targetPath);
        $bytes = filesize($targetPath);
        if (!is_string($hash) || !is_int($bytes)) {
            @unlink($targetPath);
            throw new RuntimeException('Could not verify the decrypted backup file.');
        }

        return ['bytes' => $bytes, 'sha256' => $hash];
    }

    /** @return array{string, string} */
    private function deriveKeys(string $passphrase, string $salt, int $iterations): array
    {
        $derived = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 64, true);
        return [substr($derived, 0, 32), substr($derived, 32, 32)];
    }

    private function assertPassphrase(string $passphrase): void
    {
        if (strlen($passphrase) < 12 || strlen($passphrase) > 4096) {
            throw new RuntimeException('Backup passphrase must contain between 12 and 4096 bytes.');
        }
    }

    private function incrementCounter(string $counter, int $blocks): string
    {
        for ($index = 15; $index >= 0 && $blocks > 0; $index--) {
            $sum = ord($counter[$index]) + ($blocks & 0xff);
            $counter[$index] = chr($sum & 0xff);
            $blocks = intdiv($blocks, 256) + ($sum >> 8);
        }
        if ($blocks > 0) {
            throw new RuntimeException('Backup encryption counter overflowed.');
        }
        return $counter;
    }

    /** @param resource $stream */
    private function writeAll($stream, string $contents): void
    {
        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('Could not write backup data.');
            }
            $offset += $written;
        }
    }

    /** @param resource $source @param resource $target */
    private function copyStream($source, $target): void
    {
        while (!feof($source)) {
            $chunk = fread($source, self::CHUNK_BYTES);
            if ($chunk === false) {
                throw new RuntimeException('Could not read the encrypted backup staging file.');
            }
            if ($chunk !== '') $this->writeAll($target, $chunk);
        }
    }

    /** @param resource $stream */
    private function readExact($stream, int $length): string
    {
        $contents = '';
        while (strlen($contents) < $length) {
            $chunk = fread($stream, $length - strlen($contents));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('The encrypted backup file is truncated.');
            }
            $contents .= $chunk;
        }
        return $contents;
    }
}
