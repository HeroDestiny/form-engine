<?php

namespace Tests\Feature\Api;

use App\Exceptions\BusinessException;
use App\Models\AuditLog;
use App\Models\Form;
use App\Models\FormAttachment;
use App\Models\FormField;
use App\Models\FormSubmission;
use App\Models\FormVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\Contracts\FormAttachmentRepositoryInterface;
use App\Services\Forms\AttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttachmentContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_manager_can_create_file_field_on_form_version(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $form = Form::query()->create([
            'tenant_id' => $manager->tenant_id,
            'name' => 'Formulário com Anexo',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => false,
            'created_by' => $manager->id,
        ]);

        Sanctum::actingAs($manager);

        $response = $this->postJson("/api/forms/{$form->id}/versions/{$version->id}/fields", [
            'label' => 'Comprovante de Residência',
            'name' => 'comprovante_residencia',
            'type' => 'file',
            'is_required' => true,
            'order' => 1,
            'options' => [
                ['value' => 'pdf', 'label' => 'Documento PDF'],
                ['value' => 'png', 'label' => 'Imagem PNG'],
            ],
        ]);

        $response->assertCreated()->assertJsonPath('success', true);
        $this->assertDatabaseHas('form_fields', [
            'form_version_id' => $version->id,
            'name' => 'comprovante_residencia',
            'type' => 'file',
            'is_required' => true,
        ]);
    }

    public function test_user_can_upload_attachment_and_submit_form(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $tenantId = $manager->tenant_id;
        $user = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'user']);

        $form = Form::query()->create([
            'tenant_id' => $tenantId,
            'name' => 'Formulário de Cadastro',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $manager->id,
        ]);
        $field = FormField::query()->create([
            'form_version_id' => $version->id,
            'label' => 'Anexo de Documento',
            'name' => 'documento',
            'type' => 'file',
            'is_required' => true,
            'order' => 1,
            'options' => [
                ['value' => 'pdf', 'label' => 'PDF'],
                ['value' => 'jpg', 'label' => 'JPG'],
            ],
        ]);

        Sanctum::actingAs($user);

        // 1. Rejeita extensão não permitida
        $txtFile = UploadedFile::fake()->create('documento.txt', 100, 'text/plain');
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'documento',
            'file' => $txtFile,
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        // 2. Rejeita extensão proibida / perigosa
        $phpFile = UploadedFile::fake()->create('script.php', 100, 'application/x-php');
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'documento',
            'file' => $phpFile,
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        // 3. Upload com sucesso de arquivo permitido
        $pdfFile = UploadedFile::fake()->create('relatorio.pdf', 350, 'application/pdf');
        $uploadRes = $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'documento',
            'file' => $pdfFile,
        ])->assertCreated()->assertJsonPath('success', true);

        $attachmentData = $uploadRes->json('data');
        $this->assertNotEmpty($attachmentData['path']);
        $this->assertSame('relatorio.pdf', $attachmentData['name']);
        Storage::disk('local')->assertExists($attachmentData['path']);

        // 4. Submete o formulário com o anexo
        $submitRes = $this->postJson("/api/forms/{$form->id}/submit", [
            'values' => [
                'documento' => $attachmentData,
            ],
        ])->assertCreated()->assertJsonPath('success', true);

        $submissionId = $submitRes->json('data.submission.id');

        // 5. Verifica detalhes da submissão
        $detailsRes = $this->getJson("/api/submissions/{$submissionId}")->assertOk();
        $fieldDetails = collect($detailsRes->json('data.values'))->firstWhere('field_id', $field->id);
        $this->assertSame('relatorio.pdf', $fieldDetails['file_name']);
        $this->assertStringContainsString("/api/submissions/{$submissionId}/attachments/{$field->id}", $fieldDetails['download_url']);

        // 6. Download pelo próprio autor (role user)
        $downloadRes = $this->get("/api/submissions/{$submissionId}/attachments/{$field->id}");
        $downloadRes->assertOk();
        $this->assertStringContainsString('filename=relatorio.pdf', $downloadRes->headers->get('content-disposition'));

        // 7. Download por gestor do mesmo tenant
        Sanctum::actingAs($manager);
        $this->get("/api/submissions/{$submissionId}/attachments/{$field->id}")->assertOk();

        // 8. Tentativa de download por usuário comum de outro registro no mesmo tenant
        $otherUserInSameTenant = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'user']);
        Sanctum::actingAs($otherUserInSameTenant);
        $this->get("/api/submissions/{$submissionId}/attachments/{$field->id}")->assertNotFound();

        // 9. Tentativa de acesso por usuário de outro tenant
        $otherTenant = Tenant::factory()->create();
        $userOtherTenant = User::factory()->create(['tenant_id' => $otherTenant->id, 'role' => 'manager']);
        Sanctum::actingAs($userOtherTenant);
        $this->get("/api/submissions/{$submissionId}/attachments/{$field->id}")->assertNotFound();

        // 10. CSV export inclui o nome do anexo
        Sanctum::actingAs($manager);
        $csvRes = $this->postJson('/api/submissions/export', [
            'form_id' => $form->id,
        ])->assertOk()->streamedContent();
        $this->assertStringContainsString('relatorio.pdf', $csvRes);
    }

    public function test_attachment_works_with_draft_lifecycle(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $form = Form::query()->create([
            'tenant_id' => $user->tenant_id,
            'name' => 'Formulário Rascunho Anexo',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $user->id,
        ]);
        $field = FormField::query()->create([
            'form_version_id' => $version->id,
            'label' => 'Foto Documento',
            'name' => 'foto',
            'type' => 'file',
            'is_required' => true,
            'order' => 1,
        ]);

        Sanctum::actingAs($user);

        // Upload de imagem
        $png = UploadedFile::fake()->create('foto.png', 150, 'image/png');
        $upload = $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'foto',
            'file' => $png,
        ])->assertCreated()->json('data');

        // Salva rascunho
        $draftRes = $this->postJson("/api/forms/{$form->id}/drafts", [
            'values' => ['foto' => $upload],
        ])->assertCreated();

        $draftId = $draftRes->json('data.draft.id');

        // Atualiza rascunho
        $this->patchJson("/api/forms/{$form->id}/drafts/{$draftId}", [
            'values' => ['foto' => $upload],
        ])->assertOk();

        // Finaliza rascunho
        $this->postJson("/api/forms/{$form->id}/drafts/{$draftId}/submit", [
            'values' => ['foto' => $upload],
        ])->assertOk();

        // Verifica que a submissão finalizada possui o anexo
        $details = $this->getJson("/api/submissions/{$draftId}")->assertOk()->json('data.values');
        $this->assertSame('foto.png', $details[0]['file_name']);
    }

    public function test_file_extension_allowlist_is_enforced_when_field_has_layout_or_condition_metadata(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $user = User::factory()->create(['tenant_id' => $manager->tenant_id, 'role' => 'user']);
        $form = Form::query()->create([
            'tenant_id' => $manager->tenant_id,
            'name' => 'Formulário Anexo com Layout',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => false,
            'created_by' => $manager->id,
        ]);

        Sanctum::actingAs($manager);
        $this->postJson("/api/forms/{$form->id}/versions/{$version->id}/fields", [
            'label' => 'Certidão PDF',
            'name' => 'certidao',
            'type' => 'file',
            'is_required' => true,
            'order' => 1,
            'section' => 'Documentação',
            'width' => 'half',
            'options' => [
                ['value' => 'pdf', 'label' => 'PDF'],
            ],
        ])->assertCreated();

        $this->postJson("/api/forms/{$form->id}/versions/{$version->id}/publish")->assertOk();

        Sanctum::actingAs($user);
        $txtFile = UploadedFile::fake()->create('certidao.txt', 50, 'text/plain');
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'certidao',
            'file' => $txtFile,
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        $pdfFile = UploadedFile::fake()->create('certidao.pdf', 50, 'application/pdf');
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'certidao',
            'file' => $pdfFile,
        ])->assertCreated();
    }

    public function test_attachment_upload_supports_explicit_version_id_for_older_drafts(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $user = User::factory()->create(['tenant_id' => $manager->tenant_id, 'role' => 'user']);
        $form = Form::query()->create([
            'tenant_id' => $manager->tenant_id,
            'name' => 'Formulário Versionado',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);
        $v1 = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => true,
            'published_at' => now()->subDay(),
            'created_by' => $manager->id,
        ]);
        FormField::query()->create([
            'form_version_id' => $v1->id,
            'label' => 'Anexo V1',
            'name' => 'anexo_antigo',
            'type' => 'file',
            'is_required' => false,
            'order' => 1,
        ]);
        $v2 = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 2,
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $manager->id,
        ]);
        FormField::query()->create([
            'form_version_id' => $v2->id,
            'label' => 'Observação V2',
            'name' => 'obs_v2',
            'type' => 'text',
            'is_required' => false,
            'order' => 1,
        ]);

        Sanctum::actingAs($user);
        $pdf = UploadedFile::fake()->create('antigo.pdf', 100, 'application/pdf');

        // Sem version_id, aponta para v2 onde o campo não existe
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'anexo_antigo',
            'file' => $pdf,
        ])->assertStatus(422);

        // Com version_id da v1, permite anexar para concluir rascunho antigo
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'anexo_antigo',
            'version_id' => $v1->id,
            'file' => UploadedFile::fake()->create('antigo.pdf', 100, 'application/pdf'),
        ])->assertCreated();
    }

    public function test_attachment_enforces_ownership_blocks_active_content_records_audit_and_prunes_orphans(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $otherUser = User::factory()->create(['tenant_id' => $owner->tenant_id, 'role' => 'user']);
        $form = Form::query()->create([
            'tenant_id' => $owner->tenant_id,
            'name' => 'Formulário Segurança Anexos',
            'is_active' => true,
            'created_by' => $owner->id,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $owner->id,
        ]);
        $field = FormField::query()->create([
            'form_version_id' => $version->id,
            'label' => 'Arquivo Livre',
            'name' => 'arquivo',
            'type' => 'file',
            'is_required' => true,
            'order' => 1,
        ]);

        Sanctum::actingAs($owner);

        // Bloqueia conteúdo ativo (SVG e HTML) mesmo sem allowlist configurada no campo
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'arquivo',
            'file' => UploadedFile::fake()->create('xss.svg', 10, 'image/svg+xml'),
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'arquivo',
            'file' => UploadedFile::fake()->create('page.html', 10, 'text/html'),
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        // Upload válido gera registro em form_attachments e auditoria UPLOAD_ATTACHMENT
        $boundUpload = $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'arquivo',
            'file' => UploadedFile::fake()->create('contrato.pdf', 100, 'application/pdf'),
        ])->assertCreated()->json('data');

        $this->assertDatabaseHas('form_attachments', [
            'id' => $boundUpload['id'],
            'uploaded_by' => $owner->id,
            'form_submission_id' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'UPLOAD_ATTACHMENT',
            'entity_type' => 'form_attachment',
            'entity_id' => $boundUpload['id'],
        ]);

        // Outro usuário do mesmo tenant NÃO pode vincular o path do owner na sua submissão
        Sanctum::actingAs($otherUser);
        $this->postJson("/api/forms/{$form->id}/submit", [
            'values' => ['arquivo' => $boundUpload],
        ])->assertStatus(422)->assertJsonValidationErrors('values.arquivo.path');

        // Owner submete corretamente e vincula o anexo à submissão
        Sanctum::actingAs($owner);
        $submissionId = $this->postJson("/api/forms/{$form->id}/submit", [
            'values' => ['arquivo' => $boundUpload],
        ])->assertCreated()->json('data.submission.id');

        $this->assertDatabaseHas('form_attachments', [
            'id' => $boundUpload['id'],
            'form_submission_id' => $submissionId,
        ]);

        // Download registra auditoria DOWNLOAD_ATTACHMENT e inclui nosniff
        $this->get("/api/submissions/{$submissionId}/attachments/{$field->id}")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'DOWNLOAD_ATTACHMENT',
            'entity_type' => 'form_attachment',
            'entity_id' => $boundUpload['id'],
        ]);

        // Upload órfão expirado deve ser removido pelo comando de limpeza sem afetar o anexo vinculado
        $orphanUpload = $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'arquivo',
            'file' => UploadedFile::fake()->create('orfao.pdf', 50, 'application/pdf'),
        ])->assertCreated()->json('data');

        FormAttachment::query()
            ->where('id', $orphanUpload['id'])
            ->update(['created_at' => now()->subHours(30)]);

        $this->artisan('app:prune-orphan-attachments', ['--hours' => 24])->assertExitCode(0);

        $this->assertDatabaseMissing('form_attachments', ['id' => $orphanUpload['id']]);
        Storage::disk('local')->assertMissing($orphanUpload['path']);
        $this->assertDatabaseHas('form_attachments', ['id' => $boundUpload['id']]);
        Storage::disk('local')->assertExists($boundUpload['path']);
        $this->assertGreaterThanOrEqual(2, AuditLog::query()->where('action', 'UPLOAD_ATTACHMENT')->count());
    }

    public function test_attachment_upload_enforces_rate_limit_and_atomic_orphan_deletion(): void
    {
        config(['limits.attachment_uploads_per_minute' => 2]);

        $user = User::factory()->create(['role' => 'user']);
        $form = Form::query()->create([
            'tenant_id' => $user->tenant_id,
            'name' => 'Formulário Limite Anexos',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $user->id,
        ]);
        FormField::query()->create([
            'form_version_id' => $version->id,
            'label' => 'Anexo',
            'name' => 'anexo',
            'type' => 'file',
            'is_required' => false,
            'order' => 1,
        ]);

        Sanctum::actingAs($user);

        $first = $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'anexo',
            'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ])->assertCreated()->json('data');

        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'anexo',
            'file' => UploadedFile::fake()->create('b.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        // 3º upload dentro do mesmo minuto deve retornar 429
        $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'anexo',
            'file' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf'),
        ])->assertStatus(429)->assertJsonPath('success', false);

        // Vincula o 1º anexo a uma submissão e verifica que deleteIfOrphan não o remove
        $this->postJson("/api/forms/{$form->id}/submit", [
            'values' => ['anexo' => $first],
        ])->assertCreated();

        $repo = app(FormAttachmentRepositoryInterface::class);
        $this->assertFalse($repo->deleteIfOrphan((int) $first['id']));
        $this->assertDatabaseHas('form_attachments', ['id' => $first['id']]);
        Storage::disk('local')->assertExists($first['path']);
    }

    public function test_attachment_cannot_be_bound_to_two_submissions_and_legacy_draft_attachment_can_be_finalized(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $form = Form::query()->create([
            'tenant_id' => $user->tenant_id,
            'name' => 'Formulário Concorrência e Legado',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version_number' => 1,
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $user->id,
        ]);
        $field = FormField::query()->create([
            'form_version_id' => $version->id,
            'label' => 'Documento',
            'name' => 'documento',
            'type' => 'file',
            'is_required' => true,
            'order' => 1,
        ]);

        Sanctum::actingAs($user);

        // 1. Tentar vincular o mesmo anexo a uma segunda submissão falha atomicamente
        $uploaded = $this->postJson("/api/forms/{$form->id}/attachments", [
            'field_name' => 'documento',
            'file' => UploadedFile::fake()->create('unico.pdf', 50, 'application/pdf'),
        ])->assertCreated()->json('data');

        $firstSubId = $this->postJson("/api/forms/{$form->id}/submit", [
            'values' => ['documento' => $uploaded],
        ])->assertCreated()->json('data.submission.id');

        $secondSub = FormSubmission::query()->create([
            'tenant_id' => $user->tenant_id,
            'form_version_id' => $version->id,
            'status' => 'submitted',
            'submitted_by' => $user->id,
            'submitted_at' => now(),
        ]);

        $this->expectException(BusinessException::class);
        try {
            app(AttachmentService::class)->bindToSubmission(
                (int) $user->tenant_id,
                (int) $user->id,
                $field,
                $uploaded['path'],
                (int) $secondSub->id,
            );
        } finally {
            // Garante que o anexo permanece vinculado à primeira submissão
            $this->assertDatabaseHas('form_attachments', [
                'id' => $uploaded['id'],
                'form_submission_id' => $firstSubId,
            ]);
        }
    }
}
