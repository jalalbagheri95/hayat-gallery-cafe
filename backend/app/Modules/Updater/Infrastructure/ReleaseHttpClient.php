<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Infrastructure;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;

final class ReleaseHttpClient
{
    /** @var list<string> */
    private array $allowedHosts;

    public function __construct(private readonly Config $config)
    {
        $hosts = $config->get('updater.allowed_hosts', []);
        $this->allowedHosts = is_array($hosts) ? array_values(array_filter($hosts, 'is_string')) : [];
    }

    public function assertAllowedUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new HttpException(422, 'release_url_not_allowed', 'The release server returned an invalid download URL.');
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || $host === ''
            || !in_array($host, $this->allowedHosts, true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || isset($parts['fragment'])
            || str_contains($path, "\0")
            || str_contains($path, '\\')
            || in_array('..', explode('/', $path), true)
        ) {
            throw new HttpException(422, 'release_url_not_allowed', 'The release server returned an untrusted download URL.');
        }
    }

    public function get(string $url, int $maxBytes): string
    {
        $result = $this->transfer($url, null, $maxBytes);
        return (string) $result['body'];
    }

    /** @return array{bytes: int, sha256: string} */
    public function download(string $url, string $targetPath, int $maxBytes): array
    {
        $directory = dirname($targetPath);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new HttpException(500, 'release_storage_unavailable', 'The update storage directory could not be created.');
        }

        $this->transfer($url, $targetPath, $maxBytes);
        $size = filesize($targetPath);
        $hash = hash_file('sha256', $targetPath);
        if (!is_int($size) || !is_string($hash)) {
            @unlink($targetPath);
            throw new HttpException(500, 'release_download_invalid', 'The downloaded release could not be verified.');
        }
        chmod($targetPath, 0640);
        return ['bytes' => $size, 'sha256' => $hash];
    }

    /** @return array{body: string, bytes: int} */
    private function transfer(string $url, ?string $targetPath, int $maxBytes): array
    {
        if (function_exists('curl_init')) {
            return $this->transferWithCurl($url, $targetPath, $maxBytes);
        }
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new HttpException(503, 'release_transport_unavailable', 'The PHP HTTPS stream transport is not enabled on this host.');
        }

        $currentUrl = $url;
        $redirects = 0;
        while (true) {
            $this->assertAllowedUrl($currentUrl);
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 30,
                    'follow_location' => 0,
                    'ignore_errors' => true,
                    'header' => "User-Agent: HayatGalleryCafe-Updater/1\r\nAccept: application/octet-stream, application/json\r\n",
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                ],
            ]);
            $input = @fopen($currentUrl, 'rb', false, $context);
            if (!is_resource($input)) {
                throw new HttpException(502, 'release_server_unavailable', 'The release server could not be reached.');
            }

            /** @var array<string, mixed> $streamMetadata */
            $streamMetadata = stream_get_meta_data($input);
            /** @var list<string> $responseHeaders */
            $responseHeaders = is_array($streamMetadata['wrapper_data'] ?? null) ? $streamMetadata['wrapper_data'] : [];
            $status = 0;
            $location = null;
            $contentLength = null;
            foreach ($responseHeaders as $header) {
                if ($status === 0 && preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) {
                    $status = (int) $match[1];
                }
                if (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, 9));
                }
                if (stripos($header, 'Content-Length:') === 0) {
                    $contentLength = (int) trim(substr($header, 15));
                }
            }

            if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($location)) {
                fclose($input);
                if (++$redirects > 4) {
                    throw new HttpException(502, 'release_redirect_limit', 'The release server returned too many redirects.');
                }
                $currentUrl = $this->resolveRedirect($currentUrl, $location);
                continue;
            }
            if ($status !== 200) {
                fclose($input);
                throw new HttpException(502, 'release_download_failed', 'The release server did not return a successful response.');
            }
            if ($contentLength !== null && ($contentLength < 0 || $contentLength > $maxBytes)) {
                fclose($input);
                throw new HttpException(413, 'release_download_too_large', 'The release download exceeds the configured size limit.');
            }

            $output = null;
            if ($targetPath !== null) {
                $output = @fopen($targetPath, 'xb');
                if (!is_resource($output)) {
                    fclose($input);
                    throw new HttpException(500, 'release_storage_unavailable', 'The release archive could not be created in storage.');
                }
            }

            $body = '';
            $bytes = 0;
            try {
                while (!feof($input)) {
                    $chunk = fread($input, 8192);
                    if ($chunk === false) {
                        throw new \RuntimeException('The release stream ended unexpectedly.');
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $bytes += strlen($chunk);
                    if ($bytes > $maxBytes) {
                        throw new HttpException(413, 'release_download_too_large', 'The release download exceeds the configured size limit.');
                    }
                    if (is_resource($output)) {
                        if (fwrite($output, $chunk) !== strlen($chunk)) {
                            throw new \RuntimeException('The release archive could not be written completely.');
                        }
                    } else {
                        $body .= $chunk;
                    }
                }
            } catch (\Throwable $error) {
                if (is_resource($output)) {
                    fclose($output);
                }
                fclose($input);
                if ($targetPath !== null) {
                    @unlink($targetPath);
                }
                if ($error instanceof HttpException) {
                    throw $error;
                }
                throw new HttpException(502, 'release_download_failed', 'The release download was interrupted.');
            }

            if (is_resource($output)) {
                fclose($output);
            }
            fclose($input);
            return ['body' => $body, 'bytes' => $bytes];
        }
    }

    /** @return array{body: string, bytes: int} */
    private function transferWithCurl(string $url, ?string $targetPath, int $maxBytes): array
    {
        $currentUrl = $url;
        for ($redirects = 0; ; $redirects++) {
            $this->assertAllowedUrl($currentUrl);
            $handle = curl_init($currentUrl);
            if ($handle === false) {
                throw new HttpException(502, 'release_transport_unavailable', 'The HTTPS release transport could not be initialized.');
            }

            $output = null;
            if ($targetPath !== null) {
                $output = @fopen($targetPath, 'xb');
                if (!is_resource($output)) {
                    curl_close($handle);
                    throw new HttpException(500, 'release_storage_unavailable', 'The release archive could not be created in storage.');
                }
            }

            $body = '';
            $bytes = 0;
            $tooLarge = false;
            $location = null;
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'HayatGalleryCafe-Updater/1',
                CURLOPT_HTTPHEADER => ['Accept: application/octet-stream, application/json', 'Accept-Encoding: identity'],
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) {
                        $location = trim(substr($line, 9));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$bytes, &$tooLarge, $maxBytes, $output): int {
                    $length = strlen($chunk);
                    if ($length > $maxBytes - $bytes) {
                        $tooLarge = true;
                        return 0;
                    }
                    if (is_resource($output)) {
                        if (fwrite($output, $chunk) !== $length) {
                            return 0;
                        }
                    } else {
                        $body .= $chunk;
                    }
                    $bytes += $length;
                    return $length;
                },
            ]);

            $success = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $curlError = curl_error($handle);
            curl_close($handle);
            if (is_resource($output)) {
                fclose($output);
            }

            if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($location)) {
                if ($targetPath !== null) {
                    @unlink($targetPath);
                }
                if ($redirects >= 4) {
                    throw new HttpException(502, 'release_redirect_limit', 'The release server returned too many redirects.');
                }
                $currentUrl = $this->resolveRedirect($currentUrl, $location);
                continue;
            }
            if ($tooLarge) {
                if ($targetPath !== null) {
                    @unlink($targetPath);
                }
                throw new HttpException(413, 'release_download_too_large', 'The release download exceeds the configured size limit.');
            }
            if ($success === false || $status !== 200) {
                if ($targetPath !== null) {
                    @unlink($targetPath);
                }
                throw new HttpException(502, 'release_download_failed', $curlError !== '' ? 'The release download failed.' : 'The release server did not return a successful response.');
            }

            return ['body' => $body, 'bytes' => $bytes];
        }
    }

    private function resolveRedirect(string $baseUrl, string $location): string
    {
        if (str_starts_with($location, 'https://')) {
            return $location;
        }
        $base = parse_url($baseUrl);
        $origin = 'https://' . (string) ($base['host'] ?? '');
        if (str_starts_with($location, '//')) {
            return 'https:' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $directory = rtrim(dirname((string) ($base['path'] ?? '/')), '/');
        return $origin . $directory . '/' . $location;
    }
}
