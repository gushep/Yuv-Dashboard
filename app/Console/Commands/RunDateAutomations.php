<?php

namespace App\Console\Commands;

use App\Models\BoardAutomation;
use App\Models\Task;
use App\Services\BoardAutomationEngine;
use App\Support\SprintRules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Gatilho "a data chegar" das automações dos quadros: uma vez por dia, cada regra ligada roda nas tasks do quadro
 * (não arquivadas) cuja data escolhida é hoje em São Paulo. Rodar de novo no mesmo dia não repete a regra na mesma task.
 */
#[Signature('metrics:board-automations-daily')]
#[Description('Roda as automações dos quadros com o gatilho "a data chegar" nas tasks cuja data é hoje')]
class RunDateAutomations extends Command
{
    public function handle(BoardAutomationEngine $engine): int
    {
        $today = SprintRules::today();
        $startOfDay = Carbon::parse($today, SprintRules::TIMEZONE)->startOfDay()->utc();
        $ran = 0;
        $rules = BoardAutomation::query()->where('enabled', true)->orderBy('board')->orderBy('position')->get()
            ->filter(fn (BoardAutomation $rule): bool => ($rule->trigger['type'] ?? null) === 'date_arrives');
        foreach ($rules as $rule) {
            $field = (string) ($rule->trigger['field'] ?? '');
            if (! in_array($field, ['starts_on', 'completed_on'], true)) {
                continue;
            }
            $done = $rule->runs()->where('ran_at', '>=', $startOfDay)->pluck('task_id')->filter()->all();
            Task::query()->where('board', $rule->board->value)->whereNull('archived_at')->whereDate($field, $today)
                ->whereNotIn('id', $done)->orderBy('id')
                ->each(function (Task $task) use ($engine, $rule, &$ran): void {
                    if ($engine->runScheduled($rule, $task)) {
                        $ran++;
                    }
                });
        }
        $this->info("{$ran} automação(ões) de data executada(s).");

        return self::SUCCESS;
    }
}
