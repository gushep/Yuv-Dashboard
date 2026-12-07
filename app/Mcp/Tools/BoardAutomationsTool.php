<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\BoardAutomation;
use App\Models\Task;
use App\Models\TaskAutomationRun;
use App\Models\User;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Automações de um quadro das tasks próprias (só leitura), como a lista da tela Quadros: gatilho, condições, ações,
 * quantas vezes rodou e as últimas execuções de cada uma (com a task e a mensagem de erro). Exige ver o quadro.
 */
#[Name('board-automations')]
#[Description('Lista as automações de um quadro do Metrics (funil, backlog ou tarefas; padrão tarefas), só para leitura: nome, se está ligada, gatilho, condições, ações, quantas vezes rodou e as últimas execuções (ok ou erro, com a task e a mensagem). Informe automation_id para ver só uma, com mais execuções. Criar ou alterar automações é feito na tela Quadros. Exige ver o quadro.')]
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
            'board' => ['nullable', Rule::enum(TaskBoard::class)],
            'automation_id' => ['nullable', 'integer', 'min:1'],
        ], ['board.enum' => 'Informe o quadro: funil, backlog ou tarefas.']);
        $board = TaskBoard::from($data['board'] ?? TaskBoard::Tasks->value);
        $single = isset($data['automation_id']);
        if ($single) {
            $automation = BoardAutomation::query()->find((int) $data['automation_id']);
            if ($automation === null) {
                throw new RuntimeException('Automação não encontrada.');
            }
            $board = $automation->board;
        }
        OwnTasks::authorize($user, 'viewAny', [Task::class, $board]);
        $automations = BoardAutomation::query()->where('board', $board->value)
            ->when($single, fn ($query) => $query->whereKey((int) $data['automation_id']))
            ->orderBy('position')->orderBy('id')->get();

        return [
            'quadro' => ['id' => $board->value, 'nome' => $board->label()],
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
            'trigger' => (object) $automation->trigger,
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
            'board' => $schema->string()->enum(TaskBoard::values())->description('Quadro: funil, backlog ou tarefas (padrão tarefas).'),
            'automation_id' => $schema->integer()->description('Id de uma automação (da lista), para ver só ela com mais execuções.'),
        ];
    }
}
