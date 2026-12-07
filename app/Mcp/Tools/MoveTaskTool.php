<?php

namespace App\Mcp\Tools;

use App\Http\Requests\TaskRequest;
use App\Mcp\Support\OwnTasks;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskBoardMover;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Leva a task para outro quadro (Funil → Backlog → Tarefas ou de volta) comparando as colunas, como o "mover para o
 * quadro" da tela (TaskBoardMover): status, tipo, prioridade, planejada e colunas personalizadas com opções seguem o
 * mapeamento informado, o salvo em Configurações, o mesmo rótulo ou um equivalente; o que não tem correspondência é
 * mantido ou limpo. Com `preview`, só mostra o que mudaria. Exige mover no quadro de origem e criar no de destino.
 */
#[Name('move-task')]
#[Description('Move uma task do Metrics para outro quadro (funil, backlog ou tarefas) comparando as colunas: cada valor de Status, Tipo, Prioridade, Planejada e das colunas personalizadas com opções vai para a opção do destino pelo mapeamento informado (mapping), pelo mapeamento salvo em Configurações, pelo mesmo rótulo ou por um equivalente; sem correspondência, o valor é limpo (ou mantido com keep_unmapped=true). status define direto o status no destino. Chame primeiro com preview=true, mostre à pessoa o que muda e o que fica sem correspondência (com a sugestão) e só mova depois que ela confirmar. A mudança fica no histórico da task. Identifique a task por task_id (ou item_id do Monday). Exige permissão de mover no quadro de origem e de criar no de destino.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
class MoveTaskTool extends OwnTaskTool
{
    protected function action(): TaskAction
    {
        return TaskAction::Move;
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            ...OwnTasks::identifierRules(),
            'board' => ['required', Rule::enum(TaskBoard::class)],
            'status' => ['sometimes', 'nullable', 'string', 'max:80'],
            'mapping' => ['sometimes', 'nullable', 'array'],
            'mapping.*' => ['array'],
            'keep_unmapped' => ['sometimes', 'boolean'],
            'preview' => ['sometimes', 'boolean'],
        ], [
            ...OwnTasks::identifierMessages(),
            'board.required' => 'Informe o quadro de destino.',
            'board.enum' => 'Informe o quadro: funil, backlog ou tarefas.',
            'mapping.array' => 'Informe o mapeamento como {campo: {valor na origem: valor no destino}}.',
            'mapping.*.array' => 'Informe o mapeamento como {campo: {valor na origem: valor no destino}}.',
        ]);
        $task = OwnTasks::find($data, $user);
        $target = TaskBoard::from($data['board']);
        if ($task->board === $target) {
            throw new RuntimeException("A task já está no quadro {$target->label()}.");
        }
        OwnTasks::authorize($user, 'move', [$task, $target]);
        $errors = array_key_exists('status', $data) ? TaskRequest::optionErrors($target, ['status' => $data['status']], $task) : [];
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $mover = app(TaskBoardMover::class);
        $mapping = $this->mapping($mover, $task, $target, $data);
        $keep = (bool) ($data['keep_unmapped'] ?? false);
        $plan = $this->plan($mover, $task, $target, $mapping, $keep, $user);
        if (! empty($data['preview'])) {
            return ['preview' => true, 'de' => $task->board->label(), 'para' => $target->label(), ...OwnTasks::summary($task), ...$plan];
        }

        $from = $task->board;
        $result = $mover->move([$task->id], $target, $mapping, $keep, $user);
        if ($result['skipped'] !== []) {
            throw new RuntimeException((string) $result['skipped'][0]['message']);
        }
        $task->refresh();
        if (array_key_exists('status', $data) && $task->status !== $data['status']) {
            $task->update(['status' => $data['status']]);
        }
        Log::info('Task movida pelo MCP.', ['task' => $task->id, 'from' => $from->value, 'to' => $target->value, 'user' => $user->email]);

        return ['moved' => true, 'de' => $from->label(), ...OwnTasks::summary($task), ...$plan];
    }

    /**
     * Mapeamento informado, conferido como no movimento em massa (MoveTasksRequest); o status informado vira o
     * mapeamento do status atual.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, ?string>>
     *
     * @throws RuntimeException
     */
    private function mapping(TaskBoardMover $mover, Task $task, TaskBoard $target, array $data): array
    {
        $mapping = [];
        foreach ((array) ($data['mapping'] ?? []) as $field => $pairs) {
            $field = (string) $field;
            if (! $mover->mappable($field, $task->board)) {
                throw new RuntimeException("Campo \"{$field}\" não tem opções por quadro. Use status, type, priority, planned ou custom:<chave> de uma coluna com opções.");
            }
            foreach ((array) $pairs as $origin => $destination) {
                if ($destination !== null && ! is_string($destination)) {
                    throw new RuntimeException("Valor de destino inválido no mapeamento de {$field}.");
                }
                $destination = (string) $destination;
                if ($destination !== '' && $destination !== (string) $origin && ! $mover->allowsTarget($field, $target, $destination, $task->board)) {
                    $label = TaskBoardMover::FIELD_LABELS[$field] ?? 'O valor';
                    throw new RuntimeException("{$label} \"{$destination}\" não existe no quadro {$target->label()}.");
                }
                $mapping[$field][(string) $origin] = $destination;
            }
        }
        if (array_key_exists('status', $data) && filled($task->status)) {
            $mapping['status'][(string) $task->status] = (string) ($data['status'] ?? '');
        }

        return $mapping;
    }

    /**
     * O que muda na task: cada valor que chega diferente ao destino, os sem correspondência (com a sugestão e se fica
     * mantido ou limpo) e os campos que o destino não usa.
     *
     * @param  array<string, array<string, ?string>>  $mapping
     * @return array{mudancas: list<array<string, mixed>>, semCorrespondencia: list<array<string, mixed>>, avisos: list<array<string, mixed>>}
     */
    private function plan(TaskBoardMover $mover, Task $task, TaskBoard $target, array $mapping, bool $keep, User $user): array
    {
        $preview = $mover->preview([$task->id], $target, $user);
        $changes = [];
        $missing = [];
        foreach ($preview['fields'] as $field) {
            foreach ($field['values'] as $row) {
                $resolved = $mover->resolve($field['field'], $row['value'], $task->board, $target, $mapping[$field['field']] ?? []);
                if ($resolved['match'] === TaskBoardMover::MISSING) {
                    $missing[] = ['campo' => $field['label'], 'field' => $field['field'], 'valor' => $row['value'], 'sugestao' => $resolved['suggestion'], 'resultado' => $keep ? 'mantido' : 'limpo', 'opcoes' => array_column($field['options'], 'label')];

                    continue;
                }
                if ($resolved['target'] !== $row['value']) {
                    $changes[] = ['campo' => $field['label'], 'field' => $field['field'], 'de' => $row['value'], 'para' => $resolved['target'], 'como' => $resolved['match']];
                }
            }
        }

        return ['mudancas' => $changes, 'semCorrespondencia' => $missing, 'avisos' => $preview['boardOnly']];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...OwnTasks::identifierSchema($schema),
            'board' => $schema->string()->enum(TaskBoard::values())->description('Quadro de destino: funil, backlog ou tarefas.')->required(),
            'status' => $schema->string()->description('Status no quadro de destino (de task-options com o quadro). Sem informar, o status segue o mapeamento.'),
            'mapping' => $schema->object()->description('Mapeamento opcional {campo: {valor na origem: valor no destino}}; campos: status, type, priority, planned ou custom:<chave>. Destino vazio limpa o campo.'),
            'keep_unmapped' => $schema->boolean()->description('Mantém o valor que não tem correspondência no destino (padrão false: limpa).'),
            'preview' => $schema->boolean()->description('true só mostra o que mudaria, sem mover.'),
        ];
    }
}
