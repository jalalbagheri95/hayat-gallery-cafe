<?php

declare(strict_types=1);

namespace Hayat\Modules\Updater\Application;

use Hayat\Core\Config\Config;
use Hayat\Core\Http\HttpException;
use Hayat\Modules\Updater\Infrastructure\ReleaseHttpClient;

final class ReleaseManifestVerifier
{
    public function __construct(
        private readonly Config $config,
        private readonly ReleaseHttpClient $http,
    ) {
    }

    /** @return array<string, mixed> */
    public function verify(string $rawManifest, string $signature): array
    {
        if ($rawManifest === '' || strlen($rawManifest) > 131072 || $signature === '' || strlen($signature) > 2048) {
            throw new HttpException(422, 'release_manifest_invalid', 'The release manifest or signature has an invalid size.');
        }
        $this->verifySignature($rawManifest, $signature);
        return $this->validateManifest($rawManifest);
    }

    /** Validate an administrator-uploaded manifest without a detached signature. */
    public function verifyUnsigned(string $rawManifest): array
    {
        if ($rawManifest === '' || strlen($rawManifest) > 131072) {
            throw new HttpException(422, 'release_manifest_invalid', 'The embedded release manifest has an invalid size.');
        }
        return $this->validateManifest($rawManifest);
    }

    private function verifySignature(string $rawManifest, string $signature): void
    {
        $publicKeyPath = (string) $this->config->get('updater.public_key_path', '');
        $publicKeyContents = $publicKeyPath !== '' ? @file_get_contents($publicKeyPath) : false;
        $publicKey = is_string($publicKeyContents) ? openssl_pkey_get_public($publicKeyContents) : false;
        if ($publicKey === false) {
            throw new HttpException(503, 'release_public_key_missing', 'The trusted release verification key is not installed.');
        }

        $verified = openssl_verify($rawManifest, $signature, $publicKey, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            throw new HttpException(422, 'release_signature_invalid', 'The release manifest signature is invalid.');
        }
    }

    private function validateManifest(string $rawManifest): array
    {
        try {
            $manifest = json_decode($rawManifest, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(422, 'release_manifest_invalid', 'The signed release manifest is not valid JSON.');
        }
        if (!is_array($manifest)
            || ($manifest['product'] ?? null) !== 'hayat-gallery-cafe'
            || (int) ($manifest['manifest_version'] ?? 0) !== 1
            || !is_string($manifest['version'] ?? null)
            || !preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $manifest['version'])
            || !is_string($manifest['commit'] ?? null)
            || !preg_match('/^[a-f0-9]{7,64}$/i', $manifest['commit'])
            || !is_string($manifest['min_php'] ?? null)
            || !preg_match('/^\d+\.\d+(?:\.\d+)?$/', $manifest['min_php'])
            || !is_string($manifest['min_mariadb'] ?? null)
            || !preg_match('/^\d+\.\d+(?:\.\d+)?$/', $manifest['min_mariadb'])
            || (isset($manifest['min_mysql']) && (!is_string($manifest['min_mysql']) || !preg_match('/^\d+\.\d+(?:\.\d+)?$/', $manifest['min_mysql'])))
            || !is_int($manifest['schema_min'] ?? null)
            || !is_int($manifest['schema_max'] ?? null)
            || !is_int($manifest['schema_target'] ?? null)
            || $manifest['schema_min'] < 1
            || $manifest['schema_max'] < $manifest['schema_min']
            || $manifest['schema_target'] < $manifest['schema_min']
            || $manifest['schema_target'] > $manifest['schema_max']
        ) {
            throw new HttpException(422, 'release_manifest_invalid', 'The signed release manifest is missing required compatibility metadata.');
        }

        foreach (['update_archive', 'install_archive'] as $archiveKey) {
            $archive = $manifest[$archiveKey] ?? null;
            if (!is_array($archive)
                || !is_string($archive['file'] ?? null)
                || basename($archive['file']) !== $archive['file']
                || !preg_match('/^[A-Za-z0-9._-]+\.zip$/', $archive['file'])
                || !is_string($archive['url'] ?? null)
                || !is_string($archive['sha256'] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/i', $archive['sha256'])
                || !is_int($archive['size'] ?? null)
                || $archive['size'] < 1
                || $archive['size'] > (int) $this->config->get('updater.max_archive_bytes', 104857600)
            ) {
                throw new HttpException(422, 'release_manifest_invalid', 'The signed release manifest contains invalid archive metadata.');
            }
            $this->http->assertAllowedUrl($archive['url']);
            $archivePath = parse_url($archive['url'], PHP_URL_PATH);
            if (!is_string($archivePath) || basename($archivePath) !== $archive['file']) {
                throw new HttpException(422, 'release_manifest_invalid', 'The release archive URL does not match its declared filename.');
            }
        }

        if ($manifest['update_archive']['file'] === $manifest['install_archive']['file']) {
            throw new HttpException(422, 'release_manifest_invalid', 'Install and update archives must have different filenames.');
        }

        if (isset($manifest['release_notes_url'])) {
            if (!is_string($manifest['release_notes_url'])) {
                throw new HttpException(422, 'release_manifest_invalid', 'The release notes URL is invalid.');
            }
            $this->http->assertAllowedUrl($manifest['release_notes_url']);
        }

        return $manifest;
    }
}
