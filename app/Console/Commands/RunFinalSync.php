<?php

namespace App\Console\Commands;

use App\Models\FinalSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Sincronização final com o Monday (importação completa, opções dos campos e responsáveis). BLOQUEADA de forma
 * definitiva desde a simplificação para os 12 status: o comando não lê nada do Monday, recusa com o motivo e marca como
 * falha os pedidos que tinham ficado pendentes. A opção --pending fica só para quem ainda chamar o comando assim.
 */
#[Signature('metrics:final-sync
    {--pending : Só executava se houvesse pedido pendente (sincronização bloqueada)}')]
#[Description('Bloqueado: a sincronização final com o Monday não roda mais depois da simplificação para os 12 status')]
class RunFinalSync extends Command
{
    public function handle(): int
    {
        $refused = FinalSync::refusePending();
        $this->error(FinalSync::BLOCKED_MESSAGE);
        if ($refused > 0) {
            $this->warn("{$refused} pedido(s) pendente(s) marcado(s) como falha, sem rodar.");
        }

        return self::FAILURE;
    }
}
