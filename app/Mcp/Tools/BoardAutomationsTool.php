<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\BoardAutomation;
use App\Models\Task;
use App\Models\TaskAutomationRun;
use App\Models\User;
use App\Support\BoardAutomationCatalog;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Automações das tasks próprias (só leitura), como a lista da tela Tarefas: todas as regras, que valem para a lista
 * inteira, com gatilho, condições, ações, quantas vezes rodou e as últimas execuções de cada uma (com a task e a
 * mensagem de erro). No gatilho "uma task for criada" vem onde a task nasce (`stage`). Exige ver as tasks.
 */
#[Name('board-automations')]
#[Description('Lista as automações das tasks do Metrics, só para leitura: todas as regras (valem para a lista inteira), com nome, se está ligada, gatilho, condições, ações, quantas vezes rodou e as últimas execuções (ok ou erro, com a task e a mensagem). No gatilho task_created, trigger.stage diz onde a task nasce: funil = Nova Demanda / formulário, tarefas = task criada na lista. Informe automation_id para ver só uma, com mais execuções. Criar ou alterar automações é feito na tela Tarefas. Exige ver as tasks.')]
#[IsReadOnly]
class BoardAutomationsTool extends OwnTaskTool
{
    /** Execuções mostradas por automação na lista e quando uma só é pedida. */
    private const RUNS_PER_AUTOMATION = 5;

    private const RUNS_SINGLE = 30;

    protected function action(): TaskAction
    {
        return TaskAction::View;
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'automation_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $single = isset($data['automation_id']);
        if ($single && ! BoardAutomation::query()->whereKey((int) $data['automation_id'])->exists()) {
            throw new RuntimeException('Automação não encontrada.');
        }
        OwnTasks::authorize($user, 'viewAny', [Task::class, TaskBoard::Tasks]);
        $automations = BoardAutomation::query()
            ->when($single, fn ($query) => $query->whereKey((int) $data['automation_id']))
            ->orderBy('position')->orderBy('id')->get();

        return [
            'total' => $automations->count(),
            'automacoes' => $automations->map(fn (BoardAutomation $automation): array => $this->present($automation, $single ? self::RUNS_SINGLE : self::RUNS_PER_AUTOMATION))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(BoardAutomation $automation, int $runsLimit): array
    {
        $runs = $automation->runs()->with('task:id,name,deleted_at')->orderByDesc('ran_at')->orderByDesc('id')->limit($runsLimit)->get();

        return [
            'id' => $automation->id,
            'name' => $automation->name,
            'enabled' => $automation->enabled,
            'trigger' => (object) BoardAutomationCatalog::presentTrigger($automation),
            'conditions' => $automation->conditions,
            'actions' => $automation->actions,
            'runsCount' => $automation->runs_count,
            'lastRunAt' => $automation->last_run_at?->toIso8601String(),
            'execucoes' => $runs->map(fn (TaskAutomationRun $run): array => [
                'status' => $run->status,
                'message' => $run->message,
                'task' => $run->task ? ['taskId' => $run->task->id, 'name' => $run->task->name] : null,
                'ranAt' => $run->ran_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'automation_id' => $schema->integer()->description('Id de uma automação (da lista), para ver só ela com mais execuções.'),
        ];
    }
}
