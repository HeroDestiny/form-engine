<?php

namespace App\Services\Forms;

use App\Exceptions\BusinessException;
use App\Models\FormAttachment;
use App\Models\FormField;
use App\Models\User;
use App\Repositories\Contracts\FormAttachmentRepositoryInterface;
use App\Services\AuditRecorder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttachmentService
{
    private const PROHIBITED_EXTENSIONS = [
        'php', 'phtml', 'phar', 'exe', 'bat', 'cmd', 'sh', 'bash', 'js', 'mjs', 'cjs',
        'vbs', 'scr', 'bin', 'jar', 'html', 'htm', 'xhtml', 'svg', 'xml', 'swf', 'hta', 'msi', 'ps1',
    ];

    private const PROHIBITED_MIME_TYPES = [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'application/javascript',
        'text/javascript',
        'application/x-php',
        'text/x-php',
        'application/x-sh',
        'application/x-shellscript',
        'application/x-msdownload',
        'application/x-dosexec',
        'application/x-executable',
        'application/xml',
        'text/xml',
    ];

    public function __construct(
        private readonly FormAttachmentRepositoryInterface $attachmentRepository,
        private readonly AuditRecorder $audit,
    ) {}

    public function upload(User $actor, FormField $field, UploadedFile $file): FormAttachment
    {
        $tenantId = (int) $actor->tenant_id;
        $originalName = $file->getClientOriginalName();
        $ext = strtolower($file->getClientOriginalExtension());
        $detectedMime = strtolower((string) ($file->getMimeType() ?: 'application/octet-stream'));

        if (
            $ext === ''
            || in_array($ext, self::PROHIBITED_EXTENSIONS, true)
            || in_array($detectedMime, self::PROHIBITED_MIME_TYPES, true)
            || str_contains($originalName, "\0")
            || str_contains($originalName, '..')
        ) {
            throw ValidationException::withMessages([
                'file' => ['Tipo ou extensão de arquivo não permitida por motivos de segurança.'],
            ]);
        }

        $choices = SubmissionFieldValue::choices($field);
        if (! empty($choices)) {
            $allowedExts = [];
            foreach ($choices as $opt) {
                if (isset($opt['value'])) {
                    foreach (explode(',', strtolower((string) $opt['value'])) as $item) {
                        $trimmed = trim($item);
                        if ($trimmed !== '') {
                            $allowedExts[] = $trimmed;
                        }
                    }
                }
            }
            if (! empty($allowedExts) && ! in_array($ext, $allowedExts, true)) {
                throw ValidationException::withMessages([
                    'file' => ['Permitidos apenas: '.implode(', ', $allowedExts)],
                ]);
            }
        }

        $safeOriginalName = preg_replace('/[^\p{L}\p{N}_\-\.\s]/u', '', $originalName) ?: 'anexo.'.$ext;
        $hashName = Str::random(40).'.'.$ext;
        $folder = 'tenants/'.$tenantId.'/attachments/'.date('Y/m');
        $sha256 = $file->getRealPath() ? (hash_file('sha256', $file->getRealPath()) ?: '') : '';
        $size = (int) ($file->getSize() ?: 0);

        $path = $file->storeAs($folder, $hashName, 'local');
        if ($path === false) {
            throw new BusinessException('Não foi possível armazenar o arquivo.');
        }

        try {
            return DB::transaction(function () use ($tenantId, $actor, $field, $path, $safeOriginalName, $detectedMime, $size, $sha256) {
                $attachment = $this->attachmentRepository->create([
                    'tenant_id' => $tenantId,
                    'uploaded_by' => (int) $actor->id,
                    'form_version_id' => (int) $field->form_version_id,
                    'form_field_id' => (int) $field->id,
                    'form_submission_id' => null,
                    'storage_path' => $path,
                    'original_name' => $safeOriginalName,
                    'mime_type' => $detectedMime,
                    'size_bytes' => $size,
                    'sha256' => $sha256,
                ]);

                $this->audit->record('UPLOAD_ATTACHMENT', $tenantId, 'form_attachment', $attachment->id, [
                    'form_version_id' => $field->form_version_id,
                    'form_field_id' => $field->id,
                    'size_bytes' => $size,
                    'mime_type' => $detectedMime,
                ], (int) $actor->id);

                return $attachment;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
    }

    public function validateOwnership(int $tenantId, int $userId, FormField $field, string $storagePath, ?int $submissionId = null): ?string
    {
        $attachment = $this->attachmentRepository->findByPathInTenant($tenantId, $storagePath);
        if (! $attachment) {
            return 'Anexo não encontrado ou inválido para esta unidade.';
        }
        if ((int) $attachment->form_field_id !== (int) $field->id || (int) $attachment->form_version_id !== (int) $field->form_version_id) {
            return 'O anexo informado não pertence a este campo do formulário.';
        }
        if ((int) $attachment->uploaded_by !== $userId) {
            return 'Você não tem permissão para vincular este anexo.';
        }
        if ($attachment->form_submission_id !== null && (int) $attachment->form_submission_id !== $submissionId) {
            return 'Este anexo já está vinculado a outra submissão.';
        }
        if (! Storage::disk('local')->exists($attachment->storage_path)) {
            return 'Arquivo do anexo não encontrado no armazenamento.';
        }

        return null;
    }

    public function bindToSubmission(int $tenantId, int $userId, FormField $field, string $storagePath, int $submissionId): array
    {
        $attachment = $this->attachmentRepository->findByPathInTenant($tenantId, $storagePath);
        if (
            ! $attachment
            || (int) $attachment->uploaded_by !== $userId
            || (int) $attachment->form_field_id !== (int) $field->id
            || (int) $attachment->form_version_id !== (int) $field->form_version_id
        ) {
            throw new BusinessException('O anexo informado não está mais disponível ou não pertence a este campo.');
        }

        if (! $this->attachmentRepository->bindToSubmission($tenantId, (int) $attachment->id, $submissionId)) {
            throw new BusinessException('Este anexo já está vinculado a outra submissão ou não está mais disponível.');
        }

        return [
            'path' => $attachment->storage_path,
            'name' => $attachment->original_name,
            'size' => $attachment->size_bytes,
            'mime_type' => $attachment->mime_type,
        ];
    }

    public function detachUnreferencedForSubmission(int $tenantId, int $submissionId, array $keepPaths): void
    {
        $this->attachmentRepository->detachUnreferencedForSubmission($tenantId, $submissionId, $keepPaths);
    }

    public function resolveDownloadMetadata(int $tenantId, string $storagePath, ?string $fallbackName = null): array
    {
        $attachment = $this->attachmentRepository->findByPathInTenant($tenantId, $storagePath);
        if ($attachment) {
            return [
                'id' => $attachment->id,
                'path' => $attachment->storage_path,
                'name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
            ];
        }

        $detectedMime = Storage::disk('local')->exists($storagePath)
            ? (Storage::disk('local')->mimeType($storagePath) ?: 'application/octet-stream')
            : 'application/octet-stream';

        return [
            'id' => null,
            'path' => $storagePath,
            'name' => $fallbackName ?: basename($storagePath),
            'mime_type' => $detectedMime,
        ];
    }

    public function recordDownload(User $actor, int $submissionId, int $fieldId, ?int $attachmentId): void
    {
        $this->audit->record('DOWNLOAD_ATTACHMENT', (int) $actor->tenant_id, 'form_attachment', $attachmentId, [
            'submission_id' => $submissionId,
            'field_id' => $fieldId,
        ], (int) $actor->id);
    }

    public function pruneOrphans(int $hours = 24): int
    {
        $cutoff = now()->subHours(max(1, $hours));
        $pruned = 0;

        while (true) {
            $batch = $this->attachmentRepository->listExpiredOrphans($cutoff, 100);
            if ($batch->isEmpty()) {
                break;
            }

            foreach ($batch as $attachment) {
                if ($this->attachmentRepository->deleteIfOrphan((int) $attachment->id)) {
                    Storage::disk('local')->delete($attachment->storage_path);
                    $pruned++;
                }
            }
        }

        return $pruned;
    }
}
