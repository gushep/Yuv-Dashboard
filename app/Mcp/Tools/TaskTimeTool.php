<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskTimeTracker;
use App\TaskAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Rastreamento de tempo de uma task própria (TaskTimeTracker): ver os lançamentos, iniciar e parar o cronômetro da
 * pessoa do token e lançar tempo à mão. Ler exige ver a task; registrar tempo exige editá-la, como na API. Parar e
 * lançar somam as horas no tempo real da task (com histórico assinado pela pessoa).
 */
#[Name('task-time')]
#[Description('Rastreamento de tempo de uma task do Metrics. action "list" (padrão) mostra o total, o cronômetro da pessoa e os últimos lançamentos; "start" inicia o cronômetro da pessoa na task (para o que estiver rodando em outra); "stop" para o cronômetro e soma o tempo no tempo real; "add" lança tempo à mão (minutes, de 1 a 1440, e date AAAA-MM-DD até hoje, com note opcional). Identifique a task por task_id (ou item_id do Monday). Para registrar tempo, mostre à pessoa o que será lançado e só chame depois que ela confirmar. Registrar exige permissão de editar no quadro.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class TaskTimeTool extends OwnTaskTool
{
    private const ACTIONS = ['list', 'start', 'stop', 'add'];

    protected function action(): TaskAction
    {
        return TaskAction::View;
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            ...OwnTasks::identifierRules(),
            'action' => ['nullable', 'in:'.implode(',', self::ACTIONS)],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:'.TaskTimeTracker::MAX_MANUAL_MINUTES, 'required_if:action,add'],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'required_if:action,add'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            ...OwnTasks::identifierMessages(),
            'action.in' => 'Ação inválida: use list, start, stop ou add.',
            'minutes.required_if' => 'Informe a duração em minutos.',
            'minutes.min' => 'A duração deve ser de pelo menos 1 minuto.',
            'minutes.max' => 'A duração deve ser de no máximo 24 horas por lançamento.',
            'date.required_if' => 'Informe a data do trabalho.',
            'date.date_format' => 'A data deve estar no formato AAAA-MM-DD.',
            'date.before_or_equal' => 'A data não pode ser no futuro.',
            'note.max' => 'A observação deve ter no máximo 255 caracteres.',
        ]);
        $action = $data['action'] ?? 'list';
        $task = OwnTasks::find($data, $user, $action === 'list' ? 'view' : 'update');
        $tracker = app(TaskTimeTracker::class);
        $stopped = [];
        match ($action) {
            'start' => $stopped = $tracker->start($task, $user)['stopped'],
            'stop' => $tracker->stop($task, $user),
            'add' => $tracker->addManual($task, $user, (int) $data['minutes'], Carbon::createFromFormat('Y-m-d', $data['date']), $data['note'] ?? null),
            default => null,
        };
        if ($action !== 'list') {
            Log::info('Tempo da task registrado pelo MCP.', ['task' => $task->id, 'action' => $action, 'user' => $user->email]);
        }
        $task->refresh();

        return [
            ...OwnTasks::summary($task),
            'acao' => $action,
            'realHours' => $task->real_hours === null ? null : (float) $task->real_hours,
            ...OwnTasks::timeTracking($task, $user),
            ...($stopped !== [] ? ['cronometrosParados' => array_map(fn (Task $other): array => OwnTasks::summary($other), $stopped)] : []),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...OwnTasks::identifierSchema($schema),
            'action' => $schema->string()->enum(self::ACTIONS)->description('list (padrão), start, stop ou add.'),
            'minutes' => $schema->integer()->description('Duração em minutos (1 a 1440), para add.'),
            'date' => $schema->string()->description('Dia do trabalho AAAA-MM-DD (hoje ou antes), para add.'),
            'note' => $schema->string()->description('Observação opcional do lançamento, para add.'),
        ];
    }
}
