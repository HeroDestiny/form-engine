<?php

namespace App\Repositories\Eloquent;

use App\Models\FormAttachment;
use App\Repositories\Contracts\FormAttachmentRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class FormAttachmentRepository implements FormAttachmentRepositoryInterface
{
    public function create(array $data): FormAttachment
    {
        return FormAttachment::query()->create($data);
    }

    public function findByPathInTenant(int $tenantId, string $storagePath): ?FormAttachment
    {
        return FormAttachment::query()
            ->where('tenant_id', $tenantId)
            ->where('storage_path', $storagePath)
            ->first();
    }

    public function bindToSubmission(int $tenantId, int $attachmentId, int $submissionId): bool
    {
        return FormAttachment::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $attachmentId)
            ->where(fn ($query) => $query->whereNull('form_submission_id')->orWhere('form_submission_id', $submissionId))
            ->update(['form_submission_id' => $submissionId]) === 1;
    }

    public function detachUnreferencedForSubmission(int $tenantId, int $submissionId, array $keepPaths): void
    {
        $query = FormAttachment::query()
            ->where('tenant_id', $tenantId)
            ->where('form_submission_id', $submissionId);
        if (! empty($keepPaths)) {
            $query->whereNotIn('storage_path', $keepPaths);
        }
        $query->update(['form_submission_id' => null]);
    }

    public function listExpiredOrphans(CarbonInterface $before, int $limit = 100): Collection
    {
        return FormAttachment::query()
            ->whereNull('form_submission_id')
            ->where('created_at', '<', $before)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function deleteIfOrphan(int $attachmentId): bool
    {
        return FormAttachment::query()
            ->where('id', $attachmentId)
            ->whereNull('form_submission_id')
            ->delete() === 1;
    }
}
