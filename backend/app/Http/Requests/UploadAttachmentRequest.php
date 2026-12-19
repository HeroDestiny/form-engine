<?php

namespace App\Http\Requests;

use App\Models\FormField;
use App\Models\FormVersion;
use App\Services\Forms\SubmissionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

class UploadAttachmentRequest extends ApiRequest
{
    private array $context;

    private ?FormField $targetField = null;

    protected function prepareForValidation(): void
    {
        $rawVersionId = $this->input('version_id');
        $versionId = ($rawVersionId !== null && $rawVersionId !== '')
            ? (filter_var($rawVersionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) ?: null)
            : null;

        // Valida existência e isolamento de tenant antes das regras de payload (404 em vez de 422).
        $this->context = app(SubmissionService::class)->submissionContext(
            (int) $this->user()->tenant_id,
            (int) $this->route('formId'),
            true,
            $versionId,
        );
    }

    public function rules(): array
    {
        return [
            'field_name' => ['required', 'string', 'max:100'],
            'version_id' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'file' => ['required', 'file', 'max:10240'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('field_name')) {
                return;
            }

            /** @var FormVersion $version */
            $version = $this->context['version'];
            $field = $version->fields->firstWhere('name', (string) $this->input('field_name'));

            if (! $field || $field->type !== 'file') {
                $validator->errors()->add('field_name', 'O campo informado não é um campo de anexo válido.');

                return;
            }

            $this->targetField = $field;
        });
    }

    public function targetField(): FormField
    {
        return $this->targetField;
    }

    public function attachmentFile(): UploadedFile
    {
        /** @var UploadedFile $file */
        $file = $this->validated()['file'];

        return $file;
    }
}
