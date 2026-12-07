<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\TaskChecklistItem;
use App\Models\User;
use App\Services\TaskChecklistService;
use App\TaskAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Checklist de uma task própria: listar, incluir, renomear, marcar/desmarcar e remover itens. Ler exige ver o quadro;
 * alterar exige editar a task. Cada alteração vai para o histórico, assinada pela pessoa do token.
 */
#[Name('task-checklist')]
#[Description('Checklist de uma task do Metrics. action "list" (padrão) lista os itens; "add" inclui um item (text); "rename" troca o texto (item_id do checklist e text); "check" e "uncheck" marcam ou desmarcam (item_id do checklist); "remove" exclui (item_id do checklist). Identifique a task por task_id (ou monday_item_id do Monday). Para alterar, mostre à pessoa o que vai mudar e só altere depois que ela confirmar. Alterar exige permissão de editar no quadro.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
class TaskChecklistTool extends OwnTaskTool
{
    private const ACTIONS = ['list', 'add', 'rename', 'check', 'uncheck', 'remove'];

    protected function action(): TaskAction
    {
        return TaskAction::View;
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'task_id' => ['nullable', 'integer', 'min:1', 'required_without:monday_item_id'],
            'monday_item_id' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
            'action' => ['nullable', 'in:'.implode(',', self::ACTIONS)],
            'item_id' => ['nullable', 'integer', 'min:1', 'required_if:action,rename,check,uncheck,remove'],
            'text' => ['nullable', 'string', 'max:'.TaskChecklistItem::MAX_BODY, 'required_if:action,add,rename'],
        ], [
            'task_id.required_without' => 'Informe o código da task (task_id) ou o id do card no Monday (monday_item_id).',
            'action.in' => 'Ação inválida: use list, add, rename, check, uncheck ou remove.',
            'item_id.required_if' => 'Informe o item do checklist (item_id).',
            'text.required_if' => 'Informe o texto do item.',
            'text.max' => 'O item deve ter no máximo '.TaskChecklistItem::MAX_BODY.' caracteres.',
        ]);
        $action = $data['action'] ?? 'list';
        $task = OwnTasks::find(['task_id' => $data['task_id'] ?? null, 'item_id' => $data['monday_item_id'] ?? null], $user, $action === 'list' ? 'view' : 'update');
        $checklist = app(TaskChecklistService::class);
        $item = null;
        if (isset($data['item_id']) && $action !== 'list' && $action !== 'add') {
            $item = $task->checklistItems()->whereKey($data['item_id'])->first() ?? throw new RuntimeException('Item não encontrado no checklist desta task.');
        }
        match ($action) {
            'add' => $checklist->add($task, $data['text'], $user),
            'rename' => $checklist->rename($task, $item, $data['text'], $user),
            'check', 'uncheck' => $checklist->toggle($task, $item, $action === 'check', $user),
            'remove' => $checklist->remove($task, $item, $user),
            default => null,
        };

        return ['taskId' => $task->id, 'name' => $task->name, 'acao' => $action, 'items' => $checklist->items($task)];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('Código da task no Metrics (taskId).'),
            'monday_item_id' => $schema->string()->description('Id do card no Monday que a task espelha. Use quando não souber o taskId.'),
            'action' => $schema->string()->enum(self::ACTIONS)->description('list (padrão), add, rename, check, uncheck ou remove.'),
            'item_id' => $schema->integer()->description('Id do item do checklist (de list), para rename, check, uncheck e remove.'),
            'text' => $schema->string()->description('Texto do item, para add e rename.'),
        ];
    }
}
