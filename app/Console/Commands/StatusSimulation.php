<?php

namespace App\Console\Commands;

use App\Services\StatusSimplification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Mostra, sem gravar nada, o que a migração dos 12 status (2026_12_17_100000) faria com as tasks: contagem antes e
 * depois por status (ativas e arquivadas), cada caso condicional e a conferência do total. Usa o mesmo cálculo da
 * migração (StatusSimplification::plan).
 */
#[Signature('metrics:status-simulation
    {--all : Lista também as tasks que só seguem o DE/PARA direto}')]
#[Description('Simula a migração para os 12 status oficiais (só leitura)')]
class StatusSimulation extends Command
{
    public function handle(StatusSimplification $simplification): int
    {
        $plan = collect($simplification->plan());
        $this->line('Simulação da migração para os 12 status (nada é gravado)');

        $this->newLine();
        $this->line('Antes (status atual)');
        $this->countTable($plan, 'from');
        $this->newLine();
        $this->line('Depois (status novo)');
        $this->countTable($plan, 'to');

        $listed = $this->option('all')
            ? $plan->filter(fn (array $task): bool => $task['from'] !== $task['to'] || $task['leaves_sprint'])
            : $plan->filter(fn (array $task): bool => in_array($task['rule'], StatusSimplification::CONDITIONAL_RULES, true));
        $this->newLine();
        $this->line("Casos condicionais ({$listed->count()})");
        if ($listed->isNotEmpty()) {
            $this->table(['Id', 'Nome', 'De', 'Para', 'Regra', 'Sprints', 'Arquivada'], $listed->sortBy(['rule', 'id'])->map(fn (array $task): array => [
                $task['id'], mb_strimwidth($task['name'], 0, 60, '…'), $task['from'] ?? '(vazio)', $task['to'] ?? '(vazio)',
                $task['rule'].($task['leaves_sprint'] ? ' (sai da sprint)' : ''), implode(', ', $task['sprints']), $task['archived'] ? 'sim' : 'não',
            ])->values()->all());
        }

        $changed = $plan->filter(fn (array $task): bool => $task['from'] !== $task['to'])->count();
        $this->newLine();
        $this->line('Por regra: '.$plan->countBy('rule')->sortKeys()->map(fn (int $total, string $rule): string => "{$rule} {$total}")->implode(', '));
        $total = $plan->count();
        $after = $plan->countBy(fn (array $task): string => (string) $task['to'])->sum();
        $this->info("Total: {$total} task(s) antes e {$after} depois".($total === $after ? ' (confere)' : ' (NÃO confere)')."; {$changed} mudam de status e "
            .$plan->where('leaves_sprint', true)->count().' saem da sprint.');

        $invalidSprint = $plan->contains(fn (array $task): bool => $task['sprints'] !== []
            && (blank($task['to']) || $task['rule'] === StatusSimplification::RULE_UNKNOWN));
        if ($invalidSprint) {
            $this->error('Ha status vazio ou desconhecido em sprint. Revise antes de migrar.');
        }

        return $total === $after && ! $invalidSprint ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $plan
     */
    private function countTable(Collection $plan, string $key): void
    {
        $rows = $plan->groupBy(fn (array $task): string => (string) ($task[$key] ?? '(vazio)'))
            ->map(fn (Collection $tasks, string $status): array => [
                $status,
                $tasks->where('archived', false)->where('trashed', false)->count(),
                $tasks->where('archived', true)->where('trashed', false)->count(),
                $tasks->where('trashed', true)->count(),
                $tasks->count(),
            ])->sortByDesc(4)->values();
        $this->table(['Status', 'Ativas', 'Arquivadas', 'Lixeira (inclui arquivadas)', 'Total'], [
            ...$rows->all(),
            ['Total', $rows->sum(1), $rows->sum(2), $rows->sum(3), $rows->sum(4)],
        ]);
    }
}
