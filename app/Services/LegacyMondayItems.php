<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Rotas antigas dos cards do Monday (/api/items/*, ?item=ID) com as tasks próprias como fonte
 * (METRICS_TASKS_SOURCE=metrics): o id recebido (do Monday, pelo monday_item_id, ou o id local que as telas já usam)
 * aponta para a task do Metrics e as alterações gravam nela, sem chamar o Monday.
 */
class LegacyMondayItems
{
    /** Campos da alteração em massa da tela Tarefas, pelo nome usado na tela. */
    public const BULK_FIELDS = ['Status' => 'status', 'Prioridade' => 'priority', 'Cliente' => 'client'];

    public function __construct(private TaskService $tasks) {}

    public static function active(): bool
    {
        return TaskSnapshotService::enabled();
    }

    /**
     * Task do id do card do Monday (importada) ou do próprio id local.
     */
    public function find(string $id): ?Task
    {
        if (! preg_match('/^\d{1,20}$/', $id)) {
            return null;
        }

        return Task::query()->where('monday_item_id', $id)->first()
            ?? (strlen($id) <= 18 ? Task::query()->find((int) $id) : null);
    }

    /**
     * Link com ?item=ID trocado pelo ?task=ID da task própria; null quando não há task para o card.
     *
     * @param  array<string, mixed>  $query
     */
    public function redirectPath(string $path, array $query): ?string
    {
        $task = $this->find((string) ($query['item'] ?? ''));
        if ($task === null) {
            return null;
        }
        unset($query['item']);

        return '/'.ltrim($path, '/').'?'.http_build_query([...$query, 'task' => $task->id]);
    }

    /**
     * Muda o status da task, conferindo a permissão de editar e as opções do quadro.
     *
     * @throws ValidationException
     */
    public function changeStatus(string $id, string $status, User $user): Task
    {
        return $this->change($id, 'status', $status, $user);
    }

    /**
     * Aplica o mesmo Status, Prioridade ou Cliente a várias tasks; uma recusa não impede as demais.
     *
     * @param  list<string>  $ids
     * @return array{updated: list<string>, failed: array<string, string>}
     */
    public function changeField(array $ids, string $field, string $value, User $user): array
    {
        $updated = [];
        $failed = [];
        foreach ($ids as $id) {
            try {
                $this->change((string) $id, self::BULK_FIELDS[$field], $value, $user);
                $updated[] = (string) $id;
            } catch (ValidationException $exception) {
                $failed[(string) $id] = collect($exception->errors())->flatten()->first() ?? $exception->getMessage();
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }

    /**
     * @throws ValidationException
     */
    private function change(string $id, string $field, string $value, User $user): Task
    {
        $task = $this->find($id);
        if ($task === null) {
            throw ValidationException::withMessages(['item' => 'Task não encontrada no Metrics.']);
        }
        if (! Gate::forUser($user)->allows('update', $task)) {
            throw ValidationException::withMessages(['item' => 'Sem permissão para editar esta task.']);
        }

        return $this->tasks->update($task, $this->tasks->validate([$field => $value], $task), $user);
    }
}
