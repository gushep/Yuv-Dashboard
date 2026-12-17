<?php

namespace Database\Seeders;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Support\SprintRules;
use App\TaskBoard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Cards de teste em vários status, na sprint atual, atribuídos a um usuário fictício. Nunca roda em produção.
 */
class DevTaskSeeder extends Seeder
{
    private const OPTIONS = [
        'status' => ['Backlog', 'Pronto para começar', 'Em andamento', 'QA - Testes', 'QA - Reprovado', 'QA - Aprovado', 'Aguardando Deploy', 'Implementado'],
        'type' => ['Melhoria', 'Bug', 'Suporte'],
        'priority' => ['Baixa', 'Média', 'Alta'],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('DevTaskSeeder não roda em produção.');

            return;
        }

        $assignee = User::firstOrCreate(['email' => 'teste.cards@teste.com.br'], ['name' => 'Usuário de Teste', 'password' => Str::random(40)]);
        $this->createMissingOptions();
        $sprint = Sprint::current() ?? $this->createCurrentSprint();

        foreach (self::OPTIONS['status'] as $statusIndex => $status) {
            foreach ([1, 2] as $copy) {
                $index = $statusIndex * 2 + $copy;
                $task = Task::firstOrCreate(['board' => TaskBoard::Tasks, 'name' => "[Teste] {$status} {$copy}"], [
                    'status' => $status,
                    'type' => self::OPTIONS['type'][$index % 3],
                    'priority' => self::OPTIONS['priority'][$index % 3],
                    'planned' => 'Planejada',
                    'estimate_hours' => [2, 4, 8][$index % 3],
                    'completed_on' => $status === 'Implementado' ? SprintRules::today() : null,
                    'position' => $index,
                ]);
                if ($task->wasRecentlyCreated) {
                    $task->syncAssignees([$assignee->id]);
                    $task->syncSprints([$sprint->id]);
                }
            }
        }
    }

    private function createMissingOptions(): void
    {
        foreach (self::OPTIONS as $field => $labels) {
            if (TaskFieldOption::labels($field, TaskBoard::Tasks) !== []) {
                continue;
            }
            foreach ($labels as $position => $label) {
                TaskFieldOption::firstOrCreate(['field' => $field, 'board' => TaskBoard::Tasks->value, 'label' => $label], ['position' => $position]);
            }
        }
    }

    private function createCurrentSprint(): Sprint
    {
        $today = Carbon::parse(SprintRules::today());
        $number = (int) Sprint::max('number') + 1;

        return Sprint::create([
            'number' => $number,
            'name' => "Sprint {$number}",
            'starts_on' => $today->copy()->subDays(7)->toDateString(),
            'ends_on' => $today->copy()->addDays(7)->toDateString(),
        ]);
    }
}
