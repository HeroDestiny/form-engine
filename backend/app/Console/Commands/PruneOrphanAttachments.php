<?php

namespace App\Console\Commands;

use App\Services\Forms\AttachmentService;
use Illuminate\Console\Command;

class PruneOrphanAttachments extends Command
{
    protected $signature = 'app:prune-orphan-attachments {--hours=24 : Idade mínima em horas para remover anexos órfãos}';

    protected $description = 'Remove anexos enviados que nunca foram vinculados a uma submissão ou rascunho.';

    public function handle(AttachmentService $attachments): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $removed = $attachments->pruneOrphans($hours);
        $this->info("Anexos órfãos removidos: {$removed}");

        return self::SUCCESS;
    }
}
