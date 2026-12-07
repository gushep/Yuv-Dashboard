<?php

namespace App\Console\Commands;

use App\Services\AssigneeBackfill;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Acerto único da base (e do corte em produção): cada conta vinculada ao Monday vira responsável local nas tasks
 * importadas em que era responsável no Monday (AssigneeBackfill). Pode rodar de novo sem efeito: só acrescenta quem
 * falta, sem avisos nem espelho.
 */
#[Signature('metrics:link-assignees
    {--dry-run : Só mostra o que mudaria, sem gravar}')]
#[Description('Leva para os responsáveis das tasks importadas as contas vinculadas ao Monday depois da importação (sem avisos nem espelho)')]
class LinkAssignees extends Command
{
    public function handle(AssigneeBackfill $backfill): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $results = $backfill->all($dryRun);
        if ($results === []) {
            $this->info('Nenhuma task para acertar: os responsáveis já estão em dia.');

            return self::SUCCESS;
        }
        $this->table(['Usuário', 'Id no Monday', 'Tasks'], array_map(
            fn (array $result): array => [$result['user']->name, $result['user']->monday_user_id, count($result['tasks'])],
            $results,
        ));
        $total = array_sum(array_map(fn (array $result): int => count($result['tasks']), $results));
        $this->info($dryRun ? "Simulação: {$total} task(s) ganhariam responsável. Nada foi gravado." : "{$total} task(s) ganharam responsável.");

        return self::SUCCESS;
    }
}
