<?php

namespace App\Console\Commands;

use App\Models\FinalSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sincronização final com o Monday: importação completa (todas as etapas e quadros), opções dos campos e vínculo dos
 * responsáveis, em sequência e só lendo o Monday. Com --pending (agendador, a cada minuto) só executa um pedido feito
 * pelo botão das Configurações; sem a opção, roda na hora. Uma trava impede duas execuções ao mesmo tempo.
 */
#[Signature('metrics:final-sync
    {--pending : Só executa se houver pedido pendente feito nas Configurações}')]
#[Description('Traz todos os dados do Monday uma última vez (importação completa, opções dos campos e responsáveis), sem alterar nada no Monday')]
class RunFinalSync extends Command
{
    public const LOCK = 'metrics:final-sync';

    public function handle(): int
    {
        $lock = Cache::lock(self::LOCK, 4 * 3600);
        if (! $lock->get()) {
            $this->warn('A sincronização final já está em execução.');

            return self::SUCCESS;
        }
        try {
            // Com a trava livre, uma execução marcada como em andamento foi interrompida (processo encerrado no meio).
            FinalSync::query()->where('status', FinalSync::RUNNING)->update([
                'status' => FinalSync::FAILED, 'finished_at' => now(), 'current_step' => null, 'error' => 'Execução interrompida antes de terminar.',
            ]);
            $sync = FinalSync::query()->where('status', FinalSync::PENDING)->oldest('id')->first();
            if ($sync === null) {
                if ($this->option('pending')) {
                    return self::SUCCESS;
                }
                $sync = FinalSync::query()->create(['status' => FinalSync::PENDING]);
            }

            return $this->runSteps($sync);
        } finally {
            $lock->release();
        }
    }

    private function runSteps(FinalSync $sync): int
    {
        $sync->update(['status' => FinalSync::RUNNING, 'started_at' => now(), 'output' => '', 'error' => null]);
        $output = '';
        $error = null;
        try {
            foreach (FinalSync::STEPS as $key => $step) {
                $sync->update(['current_step' => $key]);
                $this->info("{$step['label']} ({$step['command']})...");
                $code = Artisan::call($step['command']);
                $text = trim(Artisan::output());
                $output .= "== {$step['label']} ==\n{$text}\n\n";
                $sync->update(['output' => $output]);
                if ($code !== self::SUCCESS) {
                    $error = "A etapa \"{$step['label']}\" terminou com erro (código {$code}). As etapas seguintes não rodaram.";
                    break;
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $error = 'Falha inesperada: '.$exception->getMessage();
        }
        $sync->update([
            'status' => $error === null ? FinalSync::SUCCEEDED : FinalSync::FAILED,
            'finished_at' => now(), 'current_step' => null, 'output' => $output, 'error' => $error,
        ]);
        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }
        $this->info('Sincronização final concluída. Nada foi alterado no Monday.');

        return self::SUCCESS;
    }
}
