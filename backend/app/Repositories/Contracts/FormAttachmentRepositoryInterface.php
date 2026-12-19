<?php

namespace App\Repositories\Contracts;

use App\Models\FormAttachment;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface FormAttachmentRepositoryInterface
{
    public function create(array $data): FormAttachment;

    public function findByPathInTenant(int $tenantId, string $storagePath): ?FormAttachment;

    public function bindToSubmission(int $tenantId, int $attachmentId, int $submissionId): bool;

    public function detachUnreferencedForSubmission(int $tenantId, int $submissionId, array $keepPaths): void;

    public function listExpiredOrphans(CarbonInterface $before, int $limit = 100): Collection;

    public function deleteIfOrphan(int $attachmentId): bool;
}
