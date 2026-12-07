<?php

namespace App\Services;

use App\Jobs\MirrorTaskToMonday;
use App\Models\MondayConnection;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskEvent;
use App\Models\TaskMirrorChange;
use App\TaskBoard;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Espelho Metrics → Monday durante a transição: cada mudança feita no Metrics (ou pelo formulário) numa task vira uma
 * pendência em task_mirror_changes e o job MirrorTaskToMonday leva ao card só o que mudou, reaproveitando as
 * alterações que o MondayService já faz (createItem, changeItemColumns, archiveItem, postComment).
 *
 * Não há laço: só os eventos de origem "metrics" e "form" espelham (a importação e o que vem do Monday ficam de fora)
 * e o que o espelho grava de volta (monday_item_id e monday_update_id) é salvo sem eventos.
 */
class MondayMirror
{
    /** Origens do histórico que vão ao Monday (inclui as datas preenchidas pelas automações). "import" e "monday" nunca, para não voltar o que veio de lá. */
    public const SOURCES = ['metrics', 'form', 'automation'];

    /**
     * Campo da task → chave do column_map (só no quadro de Tarefas) e títulos aceitos da coluna em cada quadro, já
     * normalizados (sem acento, minúsculas). "name" é o nome do card.
     *
     * @var array<string, array{map: ?string, titles: list<string>}>
     */
    public const FIELD_COLUMNS = [
        'name' => ['map' => null, 'titles' => []],
        'status' => ['map' => 'Status', 'titles' => ['status']],
        'type' => ['map' => 'Tipo', 'titles' => ['tipo']],
        'priority' => ['map' => 'Prioridade', 'titles' => ['prioridade', 'impacto', 'severidade', 'priority']],
        'planned' => ['map' => 'Planejada', 'titles' => ['planejada']],
        'estimate_hours' => ['map' => 'EstH', 'titles' => ['tempo estimado', 'estimativa (h)', 'estimativa']],
        'real_hours' => ['map' => 'RealH', 'titles' => ['tempo real']],
        'production_bug' => ['map' => 'BugProducao', 'titles' => ['bug producao']],
        'rework' => ['map' => 'Retrabalho', 'titles' => ['retrabalho']],
        'new_feature' => ['map' => 'ValorAgregado', 'titles' => ['nova funcionalidade']],
        'client' => ['map' => 'Cliente', 'titles' => ['cliente']],
        'description' => ['map' => 'Descricao', 'titles' => ['descricao', 'descricao da demanda']],
        'requirements' => ['map' => null, 'titles' => ['requisitos']],
        'starts_on' => ['map' => null, 'titles' => ['data inicio']],
        'completed_on' => ['map' => null, 'titles' => ['data de conclusao']],
        'epic_id' => ['map' => 'Epico', 'titles' => ['epico']],
        'assignees' => ['map' => 'Responsavel', 'titles' => ['resp.', 'responsavel', 'pessoas']],
        'sprints' => ['map' => 'Sprint', 'titles' => ['sprint']],
    ];

    /** Limite de texto de cada tipo de coluna no MondayService::columnPayload. */
    private const TEXT_LIMITS = ['text' => 2000, 'long_text' => 20000];

    private static int $suppressed = 0;

    public function __construct(private MondayService $monday) {}

    public function enabled(): bool
    {
        return (bool) config('metrics.mirror_to_monday');
    }

    /**
     * Executa sem espelhar: para importações e para gravações que já vieram do Monday.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function withoutMirroring(Closure $callback): mixed
    {
        self::$suppressed++;
        try {
            return $callback();
        } finally {
            self::$suppressed--;
        }
    }

    /**
     * A gravação em curso veio do Monday ou da importação (dentro de withoutMirroring)?
     */
    public static function suppressed(): bool
    {
        return self::$suppressed > 0;
    }

    /**
     * Linha nova do histórico: vira pendência do espelho (criar, campos ou arquivar) e enfileira o envio da task.
     */
    public function record(TaskEvent $event): void
    {
        if (! $this->accepts((string) $event->source)) {
            return;
        }
        $task = $event->task;
        if ($task === null) {
            return;
        }
        $action = match (true) {
            $event->field === 'created' => $task->monday_item_id === null ? TaskMirrorChange::CREATE : null,
            $event->field === 'deleted', $event->field === 'archived_at' && $event->to_value !== null => TaskMirrorChange::ARCHIVE,
            array_key_exists((string) $event->field, self::FIELD_COLUMNS) => TaskMirrorChange::FIELDS,
            default => null,
        };
        if ($action === null) {
            return;
        }
        $change = TaskMirrorChange::query()->firstOrNew(['task_id' => $task->getKey(), 'action' => $action]);
        if ($action === TaskMirrorChange::FIELDS) {
            $change->fields = array_values(array_unique([...($change->fields ?? []), (string) $event->field]));
        }
        $change->save();
        $this->dispatch($task);
    }

    /**
     * Comentário novo escrito no Metrics (sem monday_update_id): vira pendência e enfileira o envio da task.
     */
    public function recordComment(TaskComment $comment): void
    {
        if (! $this->accepts('metrics') || $comment->monday_update_id !== null) {
            return;
        }
        TaskMirrorChange::query()->create(['task_id' => $comment->task_id, 'task_comment_id' => $comment->getKey(), 'action' => TaskMirrorChange::COMMENT]);
        $task = Task::withTrashed()->find($comment->task_id);
        if ($task !== null) {
            $this->dispatch($task);
        }
    }

    /**
     * Leva ao Monday as pendências da task, na ordem criar → campos → arquivar → comentários. Cada etapa confirmada sai
     * da tabela; a que falha guarda o erro, vai para o log e interrompe o envio (a fila tenta de novo).
     *
     * @throws Throwable
     */
    public function push(Task $task): void
    {
        $changes = TaskMirrorChange::query()->where('task_id', $task->getKey())->orderBy('id')->get();
        if ($changes->isEmpty()) {
            return;
        }
        $connection = MondayConnection::current();
        $token = (string) $connection->token;
        $gone = $task->trashed() || $task->archived_at !== null;

        if ($task->monday_item_id === null) {
            if ($gone) {
                // Nunca chegou ao Monday e já saiu do Metrics: não há card a criar nem a arquivar.
                TaskMirrorChange::query()->whereKey($changes->modelKeys())->delete();

                return;
            }
            $sent = $changes->whereIn('action', [TaskMirrorChange::CREATE, TaskMirrorChange::FIELDS]);
            $this->attempt($task, $sent->isEmpty() ? $changes->take(1) : $sent, function () use ($task, $connection, $token): void {
                $this->ensureConfigured($token);
                $this->createItem($task, $connection, $token);
            }, deleteOnSuccess: $sent);
        } else {
            $this->attempt($task, $changes->where('action', TaskMirrorChange::CREATE), fn () => null);
            $fields = $changes->where('action', TaskMirrorChange::FIELDS);
            $this->attempt($task, $fields, function () use ($task, $fields, $connection, $token): void {
                $this->ensureConfigured($token);
                $this->updateItem($task, $fields->flatMap(fn (TaskMirrorChange $change): array => $change->fields ?? [])->unique()->values()->all(), $connection, $token);
            });
        }

        $this->attempt($task, $changes->where('action', TaskMirrorChange::ARCHIVE), function () use ($task, $gone, $connection, $token): void {
            if ($gone) {
                $this->ensureConfigured($token);
                $this->monday->archiveItem($token, $connection->itemBoards(), (string) $task->monday_item_id);
            }
        });

        foreach ($changes->where('action', TaskMirrorChange::COMMENT) as $change) {
            $this->attempt($task, collect([$change]), function () use ($task, $change, $connection, $token): void {
                $comment = $change->comment;
                if ($comment === null || $comment->monday_update_id !== null) {
                    return;
                }
                $this->ensureConfigured($token);
                $updateId = $this->monday->postComment($token, array_keys($connection->itemBoards()), (string) $task->monday_item_id, $this->plainComment((string) $comment->body), $comment->authorName());
                $comment->forceFill(['monday_update_id' => $updateId])->saveQuietly();
            });
        }
    }

    /**
     * Ids das tasks com pendências no espelho (todas ou só as que falharam), para o metrics:mirror-retry.
     *
     * @return list<int>
     */
    public function pendingTaskIds(bool $onlyFailed = false): array
    {
        return TaskMirrorChange::query()
            ->when($onlyFailed, fn ($query) => $query->whereNotNull('failed_at'))
            ->distinct()->orderBy('task_id')->pluck('task_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function accepts(string $source): bool
    {
        return $this->enabled() && self::$suppressed === 0 && in_array($source, self::SOURCES, true);
    }

    private function dispatch(Task $task): void
    {
        try {
            MirrorTaskToMonday::dispatch((int) $task->getKey());
        } catch (Throwable $exception) {
            // A pendência fica gravada com o erro; a gravação no Metrics não pode falhar por causa do Monday.
            report($exception);
        }
    }

    private function ensureConfigured(string $token): void
    {
        if ($token === '') {
            throw new RuntimeException('Monday não configurado: falta o token.');
        }
    }

    /**
     * Executa uma etapa do envio. Sem erro, as pendências saem da tabela; com erro, ficam com o motivo e a tentativa.
     *
     * @param  Collection<int, TaskMirrorChange>  $changes
     * @param  Collection<int, TaskMirrorChange>|null  $deleteOnSuccess
     *
     * @throws Throwable
     */
    private function attempt(Task $task, Collection $changes, Closure $send, ?Collection $deleteOnSuccess = null): void
    {
        if ($changes->isEmpty()) {
            return;
        }
        try {
            $send();
        } catch (Throwable $exception) {
            TaskMirrorChange::query()->whereKey($changes->modelKeys())->incrementEach(['attempts' => 1], [
                'last_error' => Str::limit($exception->getMessage(), 1000), 'failed_at' => now(), 'updated_at' => now(),
            ]);
            Log::warning('Espelho no Monday falhou.', ['task_id' => $task->getKey(), 'action' => $changes->first()->action, 'error' => $exception->getMessage()]);

            throw $exception;
        }
        TaskMirrorChange::query()->whereKey(($deleteOnSuccess ?? $changes)->modelKeys())->delete();
    }

    /**
     * Cria o card no quadro da task com os campos preenchidos e grava o monday_item_id sem disparar eventos.
     */
    private function createItem(Task $task, MondayConnection $connection, string $token): void
    {
        $boardId = $this->boardId($task->board, $connection);
        $columns = $this->monday->boardColumns($token, $boardId);
        $values = array_filter(
            $this->columnValues($task, array_keys(self::FIELD_COLUMNS), $columns, $boardId, $connection),
            fn (mixed $value): bool => $value !== null && $value !== '' && $value !== false && $value !== [],
        );
        unset($values['name']);
        $created = $this->monday->createItem($token, $boardId, (string) $task->name, $values);
        $task->forceFill(['monday_item_id' => $created['id']])->saveQuietly();
    }

    /**
     * Envia ao card só os campos alterados, com o valor atual da task.
     *
     * @param  list<string>  $fields
     */
    private function updateItem(Task $task, array $fields, MondayConnection $connection, string $token): void
    {
        $boards = $connection->itemBoards();
        $board = $this->monday->itemBoard($token, $boards, (string) $task->monday_item_id);
        $values = $this->columnValues($task, $fields, $board['columns'], $board['id'], $connection);
        if ($values !== []) {
            $this->monday->changeItemColumns($token, $boards, (string) $task->monday_item_id, $values);
        }
    }

    private function boardId(TaskBoard $board, MondayConnection $connection): string
    {
        $boardId = (string) match ($board) {
            TaskBoard::Tasks => $connection->board_id,
            TaskBoard::Funnel => $connection->roadmap_board_id,
            TaskBoard::Backlog => $connection->backlog_board_id,
        };

        return $boardId !== '' ? $boardId : throw new RuntimeException("Quadro do Monday não configurado para {$board->label()}.");
    }

    /**
     * Valores no formato do editor do MondayService, por id de coluna, para os campos que o quadro tem. Campo sem
     * coluna correspondente no quadro fica de fora.
     *
     * @param  list<string>  $fields
     * @param  list<array<string, mixed>>  $columns
     * @return array<string, mixed>
     */
    private function columnValues(Task $task, array $fields, array $columns, string $boardId, MondayConnection $connection): array
    {
        $values = [];
        foreach ($fields as $field) {
            if ($field === 'name') {
                $values['name'] = (string) $task->name;

                continue;
            }
            $column = $this->column($field, $columns, $boardId, $connection);
            if ($column !== null) {
                $values[(string) $column['id']] = $this->value($task, $field, $column);
            }
        }

        return $values;
    }

    /**
     * Coluna do quadro que guarda o campo: a mapeada nas Configurações (quadro de Tarefas) ou a reconhecida pelo título.
     *
     * @param  list<array<string, mixed>>  $columns
     * @return array<string, mixed>|null
     */
    private function column(string $field, array $columns, string $boardId, MondayConnection $connection): ?array
    {
        $spec = self::FIELD_COLUMNS[$field] ?? null;
        if ($spec === null) {
            return null;
        }
        $mapped = $boardId === (string) $connection->board_id && $spec['map'] !== null ? ($connection->column_map[$spec['map']] ?? null) : null;
        if ($mapped !== null && ($column = collect($columns)->firstWhere('id', $mapped)) !== null) {
            return $column;
        }
        foreach ($spec['titles'] as $title) {
            $column = collect($columns)->first(fn (array $column): bool => $this->normalizedTitle((string) ($column['title'] ?? '')) === $title);
            if ($column !== null) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Valor atual do campo no formato que o MondayService::columnPayload espera para a coluna.
     *
     * @param  array<string, mixed>  $column
     */
    private function value(Task $task, string $field, array $column): mixed
    {
        $value = match ($field) {
            'assignees' => $task->assignees()->whereNotNull('monday_user_id')->pluck('monday_user_id')->map(fn ($id): string => (string) $id)->values()->all(),
            'sprints' => $task->sprints()->whereNotNull('sprints.monday_item_id')->pluck('sprints.monday_item_id')->map(fn ($id): string => (string) $id)->values()->all(),
            'epic_id' => array_values(array_filter([(string) $task->epic?->monday_item_id])),
            'production_bug', 'rework', 'new_feature' => (bool) $task->{$field},
            'starts_on', 'completed_on' => $task->{$field}?->format('Y-m-d') ?? '',
            default => $task->{$field} === null ? '' : (string) $task->{$field},
        };
        $limit = self::TEXT_LIMITS[(string) ($column['type'] ?? '')] ?? null;

        return $limit !== null && is_string($value) ? mb_substr($value, 0, $limit) : $value;
    }

    /** Texto do comentário com as menções @[Nome](user:ID) como @Nome. */
    private function plainComment(string $body): string
    {
        return trim((string) preg_replace(TaskComment::MENTION_PATTERN, '@$1', $body));
    }

    private function normalizedTitle(string $title): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', Str::ascii($title))));
    }
}
