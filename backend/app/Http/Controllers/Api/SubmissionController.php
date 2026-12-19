<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExportSubmissionsRequest;
use App\Http\Requests\FinalizeDraftRequest;
use App\Http\Requests\ListSubmissionsRequest;
use App\Http\Requests\SaveDraftRequest;
use App\Http\Requests\SubmitFormRequest;
use App\Http\Requests\UpdateDraftRequest;
use App\Http\Requests\UploadAttachmentRequest;
use App\Services\Forms\AttachmentService;
use App\Services\Forms\SubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubmissionController extends Controller
{
    public function __construct(
        private readonly SubmissionService $submissionService,
        private readonly AttachmentService $attachmentService,
    ) {}

    public function index(ListSubmissionsRequest $request): JsonResponse
    {
        $paginator = $this->submissionService->listForUser($request->user(), $request->validated(), $request->perPage());
        $submissions = $paginator->getCollection();

        return response()->json([
            'success' => true,
            'data' => [
                'submissions' => $submissions,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ],
            'message' => null,
            'errors' => null,
        ]);
    }

    public function listDrafts(Request $request, int $formId): JsonResponse
    {
        $drafts = $this->submissionService->listDrafts($request->user(), $formId);

        return response()->json([
            'success' => true,
            'data' => [
                'drafts' => $drafts,
            ],
            'message' => null,
            'errors' => null,
        ]);
    }

    public function show(Request $request, int $submissionId): JsonResponse
    {
        $payload = $this->submissionService->details($request->user(), $submissionId);

        return response()->json(['success' => true, 'data' => $payload, 'message' => null, 'errors' => null]);
    }

    public function export(ExportSubmissionsRequest $request): StreamedResponse
    {
        $csv = $this->submissionService->exportForUser($request->user(), $request->validated());

        return response()->streamDownload(function () use ($csv) {
            try {
                fpassthru($csv['stream']);
            } finally {
                fclose($csv['stream']);
            }
        }, $csv['filename'], ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Length' => (string) $csv['bytes']]);
    }

    public function submit(SubmitFormRequest $request, int $formId): JsonResponse
    {
        ['form' => $form, 'version' => $version] = $request->submissionContext();

        $submission = $this->submissionService->createSubmitted(
            (int) $request->user()?->tenant_id,
            (int) $request->user()?->id,
            $version,
            $request->values(),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'submission' => $submission,
                'form' => [
                    'id' => $form->id,
                    'name' => $form->name,
                    'version' => $version->version_number,
                ],
            ],
            'message' => 'Formulário enviado com sucesso!',
            'errors' => null,
        ], 201);
    }

    public function saveDraft(SaveDraftRequest $request, int $formId): JsonResponse
    {
        ['form' => $form, 'version' => $version] = $request->submissionContext();

        $draft = $this->submissionService->createDraft(
            (int) $request->user()?->tenant_id,
            (int) $request->user()?->id,
            $version,
            $request->values(),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'draft' => $draft,
                'form' => [
                    'id' => $form->id,
                    'name' => $form->name,
                    'version' => $version?->version_number,
                ],
                'fields_filled' => count($request->values()),
                'fields_total' => $version?->fields->count() ?? 0,
            ],
            'message' => 'Rascunho salvo com sucesso. Você pode continuar depois.',
            'errors' => null,
        ], 201);
    }

    public function updateDraft(UpdateDraftRequest $request, int $formId, int $submissionId): JsonResponse
    {
        $draft = $this->submissionService->saveExistingDraft($request->user(), $formId, $submissionId, $request->values());

        return response()->json(['success' => true, 'data' => ['draft' => $draft], 'message' => 'Rascunho atualizado com sucesso', 'errors' => null]);
    }

    public function finalizeDraft(FinalizeDraftRequest $request, int $formId, int $submissionId): JsonResponse
    {
        $submission = $this->submissionService->saveExistingDraft($request->user(), $formId, $submissionId, $request->values(), true);

        return response()->json(['success' => true, 'data' => ['submission' => $submission], 'message' => 'Formulário enviado com sucesso!', 'errors' => null]);
    }

    public function uploadAttachment(UploadAttachmentRequest $request, int $formId): JsonResponse
    {
        $attachment = $this->attachmentService->upload(
            $request->user(),
            $request->targetField(),
            $request->attachmentFile(),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $attachment->id,
                'path' => $attachment->storage_path,
                'name' => $attachment->original_name,
                'size' => $attachment->size_bytes,
                'mime_type' => $attachment->mime_type,
            ],
            'message' => 'Arquivo enviado com sucesso.',
            'errors' => null,
        ], 201);
    }

    public function downloadAttachment(Request $request, int $submissionId, int $fieldId): StreamedResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $details = $this->submissionService->details($request->user(), $submissionId);

        $item = collect($details['values'] ?? [])->firstWhere('field_id', $fieldId);
        if (! $item || ($item['type'] ?? '') !== 'file') {
            abort(404, 'Anexo não encontrado.');
        }

        $value = $item['value'] ?? null;
        $path = is_array($value) ? ($value['path'] ?? null) : $value;
        $filename = is_array($value) ? ($value['name'] ?? null) : basename((string) $path);

        if (! $path || ! str_starts_with($path, "tenants/{$tenantId}/attachments/") || str_contains($path, '..')) {
            abort(404, 'Anexo inválido.');
        }

        if (! Storage::disk('local')->exists($path)) {
            abort(404, 'Arquivo não encontrado no armazenamento.');
        }

        $meta = $this->attachmentService->resolveDownloadMetadata($tenantId, $path, $filename);
        $this->attachmentService->recordDownload($request->user(), $submissionId, $fieldId, $meta['id']);

        return Storage::disk('local')->download($meta['path'], $meta['name'] ?: 'anexo', [
            'Content-Type' => $meta['mime_type'] ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
