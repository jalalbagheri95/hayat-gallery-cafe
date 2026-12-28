<?php

declare(strict_types=1);

namespace Hayat\Modules\Media\Application;

use Hayat\Modules\Media\Infrastructure\MediaRepository;
use Hayat\Modules\Media\Infrastructure\MediaStorage;

final class MediaService
{
    public function __construct(
        private readonly MediaRepository $repository,
        private readonly MediaStorage $storage,
    ) {
    }

    /** @param array<string, mixed> $upload @return array<string, mixed> */
    public function upload(array $upload, string $kind, string $adminId): array
    {
        $stored = $this->storage->store($upload, $kind, $adminId);
        try {
            return $this->repository->create($stored['record']);
        } catch (\Throwable $error) {
            @unlink($stored['absolute_path']);
            throw $error;
        }
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $kind = null): array
    {
        return $this->repository->list($kind);
    }

    public function delete(string $id): void
    {
        $this->repository->delete($id);
    }
}
