<?php

namespace App\Console\Commands;

use App\Models\TaskAttachment;
use App\Services\TaskAttachmentService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Acerto único da base: os anexos gravados antes do bucket (bytes na coluna data) vão para o bucket e passam a
 * guardar só o caminho. Pode rodar de novo: só pega quem ainda não tem caminho, e o anexo que falhar fica no banco
 * para a próxima rodada.
 */
#[Signature('metrics:move-attachments-to-bucket
    {--dry-run : Só conta o que seria movido, sem gravar}')]
#[Description('Leva para o bucket os anexos das tasks que ainda estão guardados no banco')]
class MoveAttachmentsToBucket extends Command
{
    /** Anexos por lote: cada um pode ter até 50 MB em memória. */
    private const CHUNK = 10;

    public function handle(): int
    {
        $pending = TaskAttachment::query()->whereNull('path')->whereNotNull('data');
        $total = (clone $pending)->count();
        if ($total === 0) {
            $this->info('Nenhum anexo no banco: todos já estão no bucket.');

            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $this->info("Simulação: {$total} anexo(s) iriam para o bucket. Nada foi gravado.");

            return self::SUCCESS;
        }

        $moved = 0;
        $failed = [];
        $pending->select(['id', 'task_id', 'name', 'data'])->chunkById(self::CHUNK, function (Collection $attachments) use (&$moved, &$failed): void {
            foreach ($attachments as $attachment) {
                try {
                    $path = TaskAttachmentService::upload((int) $attachment->task_id, (string) $attachment->data, (string) $attachment->name);
                } catch (HttpException) {
                    $failed[] = (int) $attachment->getKey();

                    continue;
                }
                TaskAttachment::query()->whereKey($attachment->getKey())->update(['path' => $path, 'data' => null]);
                $moved++;
            }
        });

        $this->info("{$moved} de {$total} anexo(s) movido(s) para o bucket.");
        if ($failed !== []) {
            $this->error(count($failed).' anexo(s) continuam no banco por falha no bucket (ids: '.implode(', ', $failed).'). Rode de novo depois.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
