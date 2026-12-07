<?php

namespace App\Services\MondayImport;

use App\Models\BoardColumn;
use App\Models\Epic;
use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskCustomValue;
use App\Models\TaskEvent;
use App\Observers\TaskObserver;
use App\Services\BoardColumns;
use App\Services\MondayMirror;
use App\Services\MondayService;
use App\Services\TaskAttachmentService;
use App\TaskBoard;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Importa as tasks do Monday para as tabelas próprias do Metrics, só lendo o Monday. Ordem: sprints e épicos, colunas
 * dos quadros (fixas e personalizadas, MondayColumnSync), cards de todos os quadros (com os valores das colunas
 * personalizadas), vínculos (demanda, épico, sprints, responsáveis), cards arquivados ou apagados, comentários,
 * anexos e o histórico de todos os campos acompanhados e das colunas personalizadas (`custom:<key>`, log de atividades). É idempotente pelos ids do Monday (card,
 * comentário, arquivo) e, no histórico, por task + campo + horário + valor novo. O observer das tasks e o espelho
 * ficam desligados; a criação e as mudanças entram no histórico com source "import".
 *
 * Com ImportOptions::$pull é a sincronização da convivência (metrics:pull-monday): só os cards alterados desde a
 * última rodada, eventos com source "monday" e, quando o campo foi alterado no Metrics depois da última alteração
 * conhecida no Monday, o valor do Metrics fica (o conflito vai para o resumo e para o log).
 *
 * @phpstan-import-type MappedItem from MondayItemMapper
 *
 * @phpstan-type LogChange array{logId: string, itemId: string, field: string, columnId: ?string, previous: mixed, value: mixed, actor: ?string, at: Carbon}
 */
class MondayTaskImporter
{
    public const SOURCE = 'import';

    /** Origem dos eventos gravados pela sincronização incremental (metrics:pull-monday). */
    public const PULL_SOURCE = 'monday';

    private const LOG_PAGE_SIZE = 500;

    private const MAX_LOG_PAGES = 400;

    /** Mudança no Monday até este tempo depois de uma igual feita no Metrics é o próprio espelho voltando. */
    private const ECHO_MINUTES = 60;

    /** Nome dos campos de relação nos avisos de conflito. */
    private const RELATION_LABELS = ['assignees' => 'Responsáveis', 'sprints' => 'Sprints'];

    /** Ordem dos quadros no fluxo: a demanda de uma task é o card ligado de um quadro anterior. */
    private const BOARD_RANK = ['funil' => 0, 'backlog' => 1, 'tarefas' => 2];

    private ImportReport $report;

    private string $source = self::SOURCE;

    /** @var array<string, list<LogChange>> mudanças do log de atividades, por quadro */
    private array $changes = [];

    /** @var array<string, array<string, array<string, Carbon>>> última mudança no Monday por quadro, card e campo */
    private array $lastChange = [];

    /** @var array<string, true> "task|campo" em que o Metrics venceu nesta rodada */
    private array $conflicts = [];

    /** @var array<int, true> tasks criadas nesta rodada */
    private array $createdTasks = [];

    private ImportOptions $options;

    private ?Closure $progress = null;

    private string $token = '';

    private ?MondayPeopleDirectory $people = null;

    /** @var array<string, string> quadro da task => id do quadro no Monday */
    private array $boardIds = [];

    /** @var array<string, list<array<string, mixed>>> colunas por id do quadro no Monday */
    private array $columns = [];

    /** @var array<string, MondayItemMapper> */
    private array $mappers = [];

    /** @var array<string, string> */
    private array $columnMap = [];

    private ?string $sprintBoardId = null;

    private ?string $epicBoardId = null;

    /** @var array<int, MappedItem> cards lidos nesta rodada, por id da task */
    private array $imported = [];

    /** @var array<string, int> id da task por id do card no Monday, dos cards lidos nesta rodada */
    private array $importedTasks = [];

    /** @var array<string, array<string, BoardColumn>> colunas personalizadas ativas por quadro e id da coluna no Monday */
    private array $customColumns = [];

    public function __construct(
        private MondayImportClient $client,
        private MondayService $monday,
        private MondayColumnSync $columnSync,
        private BoardColumns $boardColumns,
    ) {}

    /**
     * @param  Closure(string): void|null  $progress  recebe as mensagens de andamento
     */
    public function run(MondayConnection $connection, ImportOptions $options, ?Closure $progress = null): ImportReport
    {
        $this->report = new ImportReport;
        $this->options = $options;
        $this->progress = $progress;
        $this->token = (string) $connection->token;
        $this->columnMap = array_filter((array) ($connection->column_map ?? []), 'is_string');
        $this->boardIds = array_filter([
            TaskBoard::Funnel->value => (string) $connection->roadmap_board_id,
            TaskBoard::Backlog->value => (string) $connection->backlog_board_id,
            TaskBoard::Tasks->value => (string) $connection->board_id,
        ], 'filled');
        $this->people = null;
        $this->source = $options->pull ? self::PULL_SOURCE : self::SOURCE;
        $this->mappers = $this->columns = $this->imported = $this->importedTasks = $this->customColumns = [];
        $this->changes = $this->lastChange = $this->conflicts = $this->createdTasks = [];
        $this->options = $this->withoutDeletedBoards($options);

        if ($options->dryRun) {
            DB::beginTransaction();
        }
        try {
            MondayMirror::withoutMirroring(fn () => Model::withoutEvents(fn () => $this->steps()));
        } finally {
            if ($options->dryRun) {
                DB::rollBack();
            }
        }

        return $this->report;
    }

    /**
     * Quadro excluído no Monday fica de fora com um aviso (as tasks dele já importadas continuam no Metrics como estão),
     * em vez de derrubar a importação inteira com "quadro não encontrado".
     */
    private function withoutDeletedBoards(ImportOptions $options): ImportOptions
    {
        $boards = array_values(array_filter($options->boards, fn (TaskBoard $board): bool => isset($this->boardIds[$board->value])));
        if ($boards === []) {
            return $options;
        }
        $states = $this->client->boardStates($this->token, array_map(fn (TaskBoard $board): string => $this->boardIds[$board->value], $boards));
        $kept = [];
        foreach ($options->boards as $board) {
            $boardId = $this->boardIds[$board->value] ?? null;
            if ($boardId !== null && ($states[$boardId] ?? null) === 'deleted') {
                unset($this->boardIds[$board->value]);
                $this->report->add('boards', 'skipped', "Quadro {$board->label()} ({$boardId}) foi excluído no Monday: ficou de fora; as tasks dele já importadas continuam no Metrics.");

                continue;
            }
            $kept[] = $board;
        }

        return new ImportOptions($kept, $options->steps, $options->since, $options->dryRun, $options->pull);
    }

    private function steps(): void
    {
        $this->resolveLinkedBoards();
        if ($this->options->runs('sprints')) {
            $this->importSprints();
        }
        if ($this->options->runs('epics')) {
            $this->importEpics();
        }
        // `column-options` só atualiza as colunas e as opções delas (botão das Configurações), sem cards nem valores.
        if ($this->options->runs('columns') || $this->options->runs('column-options')) {
            foreach ($this->options->boards as $board) {
                $this->attempt('columns', "colunas do quadro {$board->label()}", fn () => $this->syncColumns($board));
            }
        }
        if ($this->options->pull) {
            // A regra de conflito precisa saber quando o Monday mudou cada campo antes de aplicar os cards.
            foreach ($this->options->boards as $board) {
                $this->attempt('history', "log de atividades do quadro {$board->label()}", fn () => $this->boardChanges($board));
            }
        }
        if ($this->options->runs('items')) {
            foreach ($this->options->boards as $board) {
                $this->importItems($board);
            }
            $this->linkItems();
        } elseif ($this->options->runs('columns')) {
            foreach ($this->options->boards as $board) {
                $this->importColumnValues($board);
            }
        }
        if ($this->options->runs('archived')) {
            $this->importArchived();
        }
        $targets = $this->options->runs('items') ? $this->importedTasks : $this->storedTasks();
        if ($this->options->runs('comments')) {
            $this->importComments($targets);
        }
        if ($this->options->runs('attachments')) {
            $this->importAttachments($targets);
        }
        if ($this->options->runs('history') || $this->options->runs('columns')) {
            foreach ($this->options->boards as $board) {
                $this->importHistory($board);
            }
        }
    }

    /** Colunas do quadro no Metrics: liga as fixas e cria ou atualiza as personalizadas (MondayColumnSync). */
    private function syncColumns(TaskBoard $board): void
    {
        $boardId = $this->boardIds[$board->value] ?? null;
        if ($boardId === null) {
            return;
        }
        $this->say("Colunas: {$board->label()}...");
        $this->customColumns[$board->value] = $this->columnSync->sync($board, $this->columnsOf($boardId), $this->mapper($board), $this->report, $this->options->pull);
    }

    /**
     * Valores das colunas personalizadas das tasks já importadas, quando a etapa de cards não roda (metrics:import-columns).
     */
    private function importColumnValues(TaskBoard $board): void
    {
        $boardId = $this->boardIds[$board->value] ?? null;
        if ($boardId === null || ($this->customColumns[$board->value] ?? []) === []) {
            return;
        }
        $this->say("Valores das colunas: {$board->label()}...");
        $this->attempt('values', "valores do quadro {$board->label()}", function () use ($board, $boardId): void {
            foreach ($this->client->itemPages($this->token, $boardId, $this->options->since) as $items) {
                $tasks = Task::withTrashed()->whereIn('monday_item_id', array_map(fn (array $item): string => (string) $item['id'], $items))->get()->keyBy('monday_item_id');
                foreach ($items as $item) {
                    $task = $tasks->get((string) $item['id']);
                    if ($task === null) {
                        $this->report->add('values', 'skipped');

                        continue;
                    }
                    $this->attempt('values', "valores do card {$item['id']}", fn () => $this->recordPulled($task, $board, $this->saveCustomValues($task, $board, $item)));
                }
            }
        });
    }

    /**
     * Grava na task os valores do card nas colunas personalizadas do quadro. Na sincronização, o valor alterado no
     * Metrics depois do Monday fica (mesma regra dos campos fixos) e as mudanças voltam para o histórico.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function saveCustomValues(Task $task, TaskBoard $board, array $item): array
    {
        $values = collect($item['column_values'] ?? [])->keyBy('id');
        $pull = $this->options->pull && ! isset($this->createdTasks[(int) $task->getKey()]);
        $pending = [];
        foreach ($this->customColumns[$board->value] ?? [] as $columnId => $column) {
            $columnValue = $values->get($columnId);
            $value = is_array($columnValue) ? $this->columnSync->itemValue($column, $columnValue, $this->people()) : null;
            $before = TaskCustomValue::query()->where('task_id', $task->getKey())->where('board_column_id', $column->getKey())->first()?->value;
            if (json_encode($before) === json_encode($value) || ($pull && ! $this->mondayWins($task, $column->historyField(), $board))) {
                continue;
            }
            $change = $this->boardColumns->store($task, $column, $value);
            if ($change === null) {
                continue;
            }
            $this->report->add('values', $before === null ? 'created' : 'updated');
            if ($pull) {
                $pending[$column->historyField()] = $change;
            }
        }

        return $pending;
    }

    /** Quadros de sprints e de épicos: os ligados pelas colunas Sprint e Épico do quadro de Tarefas. */
    private function resolveLinkedBoards(): void
    {
        $tasksBoard = $this->boardIds[TaskBoard::Tasks->value] ?? null;
        if ($tasksBoard === null) {
            return;
        }
        $this->attempt('quadros', 'colunas do quadro de Tarefas', function () use ($tasksBoard): void {
            $columns = $this->columnsOf($tasksBoard);
            $byTitle = fn (string $prefix): ?string => collect($columns)->first(fn (array $column): bool => ($column['type'] ?? '') === 'board_relation'
                && str_starts_with(mb_strtolower(Str::ascii((string) $column['title'])), $prefix))['id'] ?? null;
            $this->sprintBoardId = MondayItemMapper::linkedBoard($columns, $this->columnMap['Sprint'] ?? $byTitle('sprint'));
            $this->epicBoardId = MondayItemMapper::linkedBoard($columns, $this->columnMap['Epico'] ?? $byTitle('epico'));
        });
    }

    private function importSprints(): void
    {
        if ($this->sprintBoardId === null) {
            $this->report->add('sprints', 'errors', 'Quadro de sprints não encontrado (coluna Sprint do quadro de Tarefas).');

            return;
        }
        $this->say('Sprints...');
        $this->attempt('sprints', 'quadro de sprints', function (): void {
            $columns = $this->columnsOf($this->sprintBoardId);
            $completion = collect($columns)->first(fn (array $column): bool => $column['id'] === 'sprint_completion'
                || (($column['type'] ?? '') === 'checkbox' && str_starts_with(mb_strtolower(Str::ascii((string) $column['title'])), 'concluido')))['id'] ?? null;
            foreach ($this->client->itemPages($this->token, $this->sprintBoardId, $this->options->since) as $items) {
                foreach ($items as $item) {
                    $this->attempt('sprints', "sprint {$item['id']}", fn () => $this->saveSprint($item, $completion));
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function saveSprint(array $item, ?string $completionColumn): void
    {
        if (! preg_match('/\bSprint\s*(\d+)\b/iu', (string) $item['name'], $matches)) {
            $this->report->add('sprints', 'skipped');

            return;
        }
        $mondayId = (string) $item['id'];
        $sprint = Sprint::query()->where('monday_item_id', $mondayId)->first()
            ?? Sprint::query()->where('number', (int) $matches[1])->first() ?? new Sprint;
        [$start, $end] = $this->period($item);
        $values = collect($item['column_values'] ?? []);
        $checked = filter_var(json_decode((string) ($values->firstWhere('id', $completionColumn)['value'] ?? ''), true)['checked'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $sprint->fill(['number' => (int) $matches[1], 'name' => mb_substr((string) $item['name'], 0, 255), 'starts_on' => $start, 'ends_on' => $end, 'monday_item_id' => $mondayId]);
        $sprint->completed_at = $checked ? ($sprint->completed_at ?? ($end ? Carbon::parse($end)->endOfDay() : now())) : null;
        $this->saveCounted('sprints', $sprint);
    }

    private function importEpics(): void
    {
        if ($this->epicBoardId === null) {
            $this->report->add('epics', 'errors', 'Quadro de épicos não encontrado (coluna Épico do quadro de Tarefas).');

            return;
        }
        $this->say('Épicos...');
        $this->attempt('epics', 'quadro de épicos', function (): void {
            $columns = $this->columnsOf($this->epicBoardId);
            $status = collect($columns)->first(fn (array $column): bool => ($column['type'] ?? '') === 'status'
                && in_array(mb_strtolower(Str::ascii(trim((string) $column['title']))), ['fase', 'status'], true))['id'] ?? null;
            foreach ($this->client->itemPages($this->token, $this->epicBoardId, $this->options->since) as $items) {
                foreach ($items as $item) {
                    $this->attempt('epics', "épico {$item['id']}", function () use ($item, $status): void {
                        $epic = Epic::query()->firstOrNew(['monday_item_id' => (string) $item['id']]);
                        [$start, $end] = $this->period($item);
                        $label = trim((string) (collect($item['column_values'] ?? [])->firstWhere('id', $status)['text'] ?? ''));
                        $epic->fill(['name' => mb_substr((string) $item['name'], 0, 255), 'status' => $label === '' ? null : mb_substr($label, 0, 80), 'starts_on' => $start, 'ends_on' => $end]);
                        $this->saveCounted('epics', $epic);
                    });
                }
            }
        });
    }

    private function importItems(TaskBoard $board): void
    {
        $boardId = $this->boardIds[$board->value] ?? null;
        if ($boardId === null) {
            $this->report->add('tasks', 'errors', "Quadro {$board->label()} não configurado no Monday.");

            return;
        }
        $this->attempt('tasks', "quadro {$board->label()}", function () use ($board, $boardId): void {
            $mapper = $this->mapper($board);
            $read = 0;
            foreach ($this->client->itemPages($this->token, $boardId, $this->options->since) as $items) {
                foreach ($items as $item) {
                    $this->attempt('tasks', "card {$item['id']}", fn () => $this->saveTask($mapper, $item));
                }
                $read += count($items);
                $this->say("{$board->label()}: {$read} card(s) lido(s)");
            }
        });
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function saveTask(MondayItemMapper $mapper, array $item): void
    {
        $mapped = $mapper->map($item);
        $mondayId = (string) $item['id'];
        $task = Task::withTrashed()->firstOrNew(['monday_item_id' => $mondayId]);
        $pending = [];
        if ($this->options->pull && $task->exists) {
            // O card está no items_page, então está ativo no Monday: arquivamento feito lá e desfeito também vale.
            $pending = $this->pullAttributes($task, [...$mapped['attributes'], 'archived_at' => null], $mapper->board);
        } else {
            $task->fill($mapped['attributes']);
        }
        $task->monday_people = $mapped['people'] === [] ? null
            : array_map(fn (string $id): array => ['id' => $id, 'name' => (string) $this->people()->name($id)], $mapped['people']);
        $creator = $this->people()->userId($mapped['creatorId']);
        $createdAt = $mapped['createdAt'] ? $this->moment($mapped['createdAt']) : null;
        if (! $task->exists) {
            $task->created_by = $creator;
            if ($createdAt !== null) {
                $task->created_at = $createdAt;
            }
        }
        $isNew = ! $task->exists;
        $this->saveCounted('tasks', $task);
        if ($isNew) {
            $this->createdTasks[(int) $task->getKey()] = true;
        }
        if (! $task->events()->where('field', 'created')->exists()) {
            TaskEvent::query()->create([
                'task_id' => $task->getKey(), 'user_id' => $creator, 'field' => 'created', 'from_value' => null,
                'to_value' => $task->board->value, 'source' => $this->source, 'occurred_at' => $createdAt ?? now(),
            ]);
        }
        if (isset($this->customColumns[$mapper->board->value])) {
            $pending = [...$pending, ...$this->saveCustomValues($task, $mapper->board, $item)];
        }
        $this->recordPulled($task, $mapper->board, $pending);
        $this->imported[(int) $task->getKey()] = $mapped;
        $this->importedTasks[$mondayId] = (int) $task->getKey();
    }

    /** Demanda de origem, épico, sprints e responsáveis dos cards lidos, depois que todos os quadros entraram. */
    private function linkItems(): void
    {
        if ($this->imported === []) {
            return;
        }
        $this->say('Vínculos...');
        $tasks = Task::withTrashed()->whereNotNull('monday_item_id')->get(['id', 'monday_item_id', 'board'])
            ->mapWithKeys(fn (Task $task): array => [(string) $task->monday_item_id => ['id' => (int) $task->getKey(), 'rank' => self::BOARD_RANK[$task->board->value]]]);
        $sprints = Sprint::query()->whereNotNull('monday_item_id')->pluck('id', 'monday_item_id');
        $sprintsByNumber = Sprint::query()->pluck('id', 'number');
        $epics = Epic::query()->whereNotNull('monday_item_id')->pluck('id', 'monday_item_id');

        foreach ($this->imported as $taskId => $mapped) {
            $this->attempt('links', "vínculos da task {$taskId}", function () use ($taskId, $mapped, $tasks, $sprints, $sprintsByNumber, $epics): void {
                $task = Task::withTrashed()->findOrFail($taskId);
                $rank = self::BOARD_RANK[$task->board->value];
                $demand = collect($mapped['demandLinks'])->map(fn (string $id): ?array => $tasks->get($id))
                    ->filter(fn (?array $linked): bool => $linked !== null && $linked['rank'] < $rank)->sortByDesc('rank')->first();
                $epic = collect($mapped['epicLinks'])->map(fn (string $id): ?int => $epics->get($id))->filter()->first();
                $board = $mapped['attributes']['board'];
                $pull = $this->options->pull && ! isset($this->createdTasks[$taskId]);
                $links = ['demand_id' => $demand['id'] ?? null, 'epic_id' => $epic];
                $pending = [];
                if ($pull) {
                    $pending = $this->pullAttributes($task, $links, $board);
                } else {
                    $task->fill($links);
                }
                $changed = $task->isDirty();
                $task->save();

                $sprintIds = collect($mapped['sprintLinks'])->map(fn (string $id): ?int => $sprints->get($id))->filter();
                if ($sprintIds->isEmpty()) {
                    $sprintIds = collect($mapped['sprintNumbers'])->map(fn (int $number): ?int => $sprintsByNumber->get($number))->filter();
                }
                $userIds = collect($mapped['people'])->map(fn (string $id): ?int => $this->people()->userId($id))->filter();
                foreach (['sprints' => [$task->sprints(), 'sprints.id', $sprintIds], 'assignees' => [$task->assignees(), 'users.id', $userIds]] as $field => [$relation, $key, $ids]) {
                    $after = $ids->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
                    if ($pull) {
                        $before = $relation->pluck($key)->map(fn ($id): int => (int) $id)->sort()->values()->all();
                        if ($before === $after || ! $this->mondayWins($task, $field, $board)) {
                            continue;
                        }
                        $pending[$field] = [$before, $after];
                    }
                    $result = $relation->sync($after);
                    $changed = $changed || $result['attached'] !== [] || $result['detached'] !== [];
                }
                $this->recordPulled($task, $board, $pending);
                if ($changed) {
                    $this->report->add('links', 'updated');
                }
            });
        }
    }

    /**
     * @param  array<string, int>  $targets  id da task por id do card no Monday
     */
    private function importComments(array $targets): void
    {
        if ($targets === []) {
            return;
        }
        $this->say('Comentários de '.count($targets).' card(s)...');
        $this->attempt('comments', 'leitura dos comentários', function () use ($targets): void {
            $read = 0;
            foreach ($this->client->updates($this->token, array_map('strval', array_keys($targets))) as $itemId => $updates) {
                $taskId = $targets[$itemId] ?? null;
                foreach ($taskId === null ? [] : $updates as $update) {
                    foreach ([$update, ...($update['replies'] ?? [])] as $entry) {
                        $this->attempt('comments', "comentário {$entry['id']}", fn () => $this->saveComment($taskId, $entry));
                    }
                }
                if (++$read % 100 === 0) {
                    $this->say("Comentários: {$read} card(s) lido(s)");
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function saveComment(int $taskId, array $entry): void
    {
        $createdAt = $this->moment((string) $entry['created_at']);
        if ($this->options->since !== null && $createdAt->lessThan($this->options->since)) {
            $this->report->add('comments', 'skipped');

            return;
        }
        [$body, $signedBy] = $this->commentBody((string) ($entry['body'] ?? ''));
        $creatorId = filled($entry['creator_id'] ?? null) ? (string) $entry['creator_id'] : null;
        $userId = $signedBy !== null ? $this->people()->userIdByName($signedBy) : $this->people()->userId($creatorId);
        $comment = TaskComment::withTrashed()->firstOrNew(['monday_update_id' => (string) $entry['id']]);
        $comment->fill([
            'task_id' => $taskId,
            'user_id' => $userId,
            'author_name' => $userId !== null ? null : mb_substr($signedBy ?? ($entry['creator']['name'] ?? null) ?? 'Automação', 0, 255),
            'body' => $body === '' ? 'Arquivo anexado.' : $body,
        ]);
        $comment->created_at = $createdAt;
        $comment->updated_at = $createdAt;
        $this->saveCounted('comments', $comment);
        $comment->syncMentions();
    }

    /**
     * Texto do comentário a partir do HTML do Monday: menções a usuários do Metrics viram @[Nome](user:ID), e a
     * assinatura dos comentários enviados pelo Metrics ("Enviado por X pelo Yuv Sprint Metrics") indica o autor.
     *
     * @return array{0: string, 1: ?string} texto e quem assinou
     */
    private function commentBody(string $html): array
    {
        $signedBy = null;
        $html = (string) preg_replace_callback('/<p>\s*<em>\s*Enviado por (.+?) pelo Yuv Sprint Metrics\s*<\/em>\s*<\/p>/iu', function (array $matches) use (&$signedBy): string {
            $signedBy = trim(html_entity_decode(strip_tags($matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return '';
        }, $html);
        $html = (string) preg_replace_callback('/<a\b([^>]*)>(.*?)<\/a>/is', function (array $matches): string {
            if (! preg_match('/data-mention-id="(\d+)"|user_mention[^>]*\/users\/(\d+)/i', $matches[1], $mention)) {
                return $matches[0];
            }
            $name = trim(str_replace([']', "\n"], '', ltrim(html_entity_decode(strip_tags($matches[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'), '@')));
            $userId = $this->people()->userId(($mention[1] ?? '') !== '' ? $mention[1] : ($mention[2] ?? null));

            return $userId !== null && $name !== '' ? '@['.mb_substr($name, 0, 120).'](user:'.$userId.')' : '@'.$name;
        }, $html);
        $text = (string) preg_replace(['/<br\s*\/?>/i', '/<\/(p|div|li|h\d|tr)>/i', '/<li[^>]*>/i'], ["\n", "\n", '• '], $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return [trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\u{00A0}", ' ', $text))), $signedBy !== '' ? $signedBy : null];
    }

    /**
     * @param  array<string, int>  $targets  id da task por id do card no Monday
     */
    private function importAttachments(array $targets): void
    {
        if ($targets === []) {
            return;
        }
        $this->say('Anexos de '.count($targets).' card(s)...');
        $this->attempt('attachments', 'leitura dos anexos', function () use ($targets): void {
            $comments = TaskComment::withTrashed()->whereNotNull('monday_update_id')->pluck('id', 'monday_update_id');
            foreach ($this->client->assets($this->token, array_map('strval', array_keys($targets))) as $itemId => $data) {
                $taskId = $targets[$itemId] ?? null;
                foreach ($taskId === null ? [] : $data['assets'] as $asset) {
                    $commentId = $comments->get($data['updateOf'][(string) $asset['id']] ?? '');
                    $this->attempt('attachments', "anexo {$asset['id']}", fn () => $this->saveAttachment($taskId, $commentId, $itemId, $asset));
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $asset
     */
    private function saveAttachment(int $taskId, ?int $commentId, string $itemId, array $asset): void
    {
        $name = mb_substr((string) (($asset['name'] ?? '') ?: 'arquivo'), 0, 255);
        $existing = TaskAttachment::query()->where('monday_asset_id', (string) $asset['id'])->first();
        if ($existing !== null) {
            $existing->fill(['task_id' => $taskId, 'task_comment_id' => $commentId, 'name' => $name]);
            $this->saveCounted('attachments', $existing);

            return;
        }
        $limit = TaskAttachment::MAX_KILOBYTES * 1024;
        $tooBig = fn (int $bytes): string => sprintf('Anexo "%s" (%.1f MB) do card %s acima do limite de %d MB: não importado.', $name, $bytes / 1048576, $itemId, TaskAttachment::MAX_KILOBYTES / 1024);
        if ((int) ($asset['file_size'] ?? 0) > $limit) {
            $this->report->add('attachments', 'skipped', $tooBig((int) $asset['file_size']));

            return;
        }
        if ($this->options->dryRun) {
            $this->report->add('attachments', 'created');

            return;
        }
        $file = filled($asset['public_url'] ?? null) ? $this->client->download((string) $asset['public_url']) : null;
        if ($file === null) {
            throw new RuntimeException("o Monday não liberou o download de \"{$name}\" do card {$itemId}");
        }
        if (strlen($file['bytes']) > $limit) {
            $this->report->add('attachments', 'skipped', $tooBig(strlen($file['bytes'])));

            return;
        }
        TaskAttachment::query()->create([
            'task_id' => $taskId,
            'task_comment_id' => $commentId,
            'user_id' => $this->people()->userId(isset($asset['uploaded_by']['id']) ? (string) $asset['uploaded_by']['id'] : null),
            'name' => $name,
            'mime' => mb_substr($this->mime($file['mime'], (string) ($asset['file_extension'] ?? '')), 0, 120),
            'size' => strlen($file['bytes']),
            'path' => TaskAttachmentService::upload($taskId, $file['bytes'], $name),
            'monday_asset_id' => (string) $asset['id'],
        ]);
        $this->report->add('attachments', 'created');
    }

    /**
     * Cards arquivados ou apagados no Monday viram archived_at. O items_page só lista cards ativos, por isso a situação
     * é conferida por id (MondayImportClient::itemStates): na importação, as tasks já gravadas que não vieram ativas
     * nesta leitura; na sincronização, só os cards com arquivamento ou exclusão no log do período. Card arquivado no
     * Monday que nunca foi importado não aparece em lista nenhuma do quadro e fica de fora.
     */
    private function importArchived(): void
    {
        $this->attempt('archived', 'cards arquivados ou apagados no Monday', function (): void {
            $candidates = Task::withTrashed()->whereIn('board', array_map(fn (TaskBoard $board): string => $board->value, $this->options->boards))
                ->whereNotNull('monday_item_id')->whereNull('archived_at')->get()
                ->reject(fn (Task $task): bool => isset($this->importedTasks[(string) $task->monday_item_id]));
            if ($this->options->pull) {
                $candidates = $candidates->filter(fn (Task $task): bool => isset($this->lastChange[$task->board->value][(string) $task->monday_item_id]['archived_at']));
            }
            if ($candidates->isEmpty()) {
                return;
            }
            $this->say('Arquivados: conferindo '.$candidates->count().' card(s) no Monday...');
            $states = $this->client->itemStates($this->token, $candidates->map(fn (Task $task): string => (string) $task->monday_item_id)->values()->all());
            foreach ($candidates as $task) {
                $itemId = (string) $task->monday_item_id;
                if (($states[$itemId] ?? 'deleted') === 'active') {
                    continue;
                }
                $this->attempt('archived', "card {$itemId}", function () use ($task, $itemId): void {
                    $this->boardChanges($task->board);
                    if ($this->options->pull && ! $this->mondayWins($task, 'archived_at', $task->board)) {
                        return;
                    }
                    $at = $this->lastChange[$task->board->value][$itemId]['archived_at'] ?? now();
                    $task->archived_at = $at;
                    $task->save();
                    TaskEvent::query()->create([
                        'task_id' => $task->getKey(), 'user_id' => null, 'field' => 'archived_at', 'from_value' => null,
                        'to_value' => TaskObserver::plain('archived_at', $task->getAttributes()['archived_at']), 'source' => $this->source, 'occurred_at' => $at,
                    ]);
                    $this->report->add('archived', 'updated');
                });
            }
        });
    }

    /**
     * Histórico do quadro a partir do log de atividades (cópia local e log atual): um evento por mudança de campo
     * acompanhado, no formato do TaskObserver. Pula o que já está gravado (task + campo + horário + valor novo), o que
     * perdeu no conflito desta rodada e o eco do espelho (a mesma mudança feita antes no Metrics).
     */
    private function importHistory(TaskBoard $board): void
    {
        if (! isset($this->boardIds[$board->value])) {
            return;
        }
        $this->say("Histórico: {$board->label()}...");
        $this->attempt('history', "histórico do quadro {$board->label()}", function () use ($board): void {
            $changes = $this->boardChanges($board);
            $tasks = Task::withTrashed()->where('board', $board->value)->whereNotNull('monday_item_id')->pluck('id', 'monday_item_id')->all();
            if ($changes === [] || $tasks === []) {
                return;
            }
            [$known, $echoes] = $this->recordedEvents(array_map('intval', array_values($tasks)));
            $values = $this->fieldValues($board);
            foreach ($changes as $change) {
                $taskId = isset($tasks[$change['itemId']]) ? (int) $tasks[$change['itemId']] : null;
                $field = $change['field'];
                $custom = str_starts_with($field, BoardColumn::CUSTOM_PREFIX);
                if ($taskId === null || ! $this->options->runs($custom ? 'columns' : 'history')) {
                    continue;
                }
                $longText = in_array($field, TaskObserver::LONG_TEXT, true);
                [$from, $to] = match (true) {
                    $custom => $this->customHistory($board, $change),
                    $field === 'archived_at' => [null, $change['at']->format('Y-m-d H:i:s')],
                    $longText => [null, null],
                    default => [$values->value($field, $change['columnId'], $change['previous']), $values->value($field, $change['columnId'], $change['value'])],
                };
                $key = $this->eventKey($taskId, $field, $change['at']->format('Y-m-d H:i:s'), $to);
                if (isset($this->conflicts["{$taskId}|{$field}"]) || ($from === $to && ! $longText) || isset($known[$key])
                    || $this->isEcho($echoes["{$taskId}|{$field}"] ?? [], $to, $change['at'])) {
                    $this->report->add('history', 'skipped');

                    continue;
                }
                $known[$key] = true;
                TaskEvent::query()->create([
                    'task_id' => $taskId, 'user_id' => $this->people()->userId($change['actor']), 'field' => $field,
                    'from_value' => $from, 'to_value' => $to, 'source' => $this->source, 'occurred_at' => $change['at'],
                ]);
                $this->report->add('history', 'created');
            }
        });
    }

    /**
     * Valores anterior e novo de uma mudança do log numa coluna personalizada, no formato do histórico dela.
     *
     * @param  LogChange  $change
     * @return array{0: mixed, 1: mixed}
     */
    private function customHistory(TaskBoard $board, array $change): array
    {
        $column = $this->customColumns[$board->value][(string) $change['columnId']] ?? null;
        if ($column === null) {
            return [null, null];
        }
        $labels = MondayItemMapper::statusLabels($this->columnsOf($this->boardIds[$board->value]), $change['columnId']);

        return [
            $this->columnSync->logValue($column, $change['previous'], $labels, $this->people()),
            $this->columnSync->logValue($column, $change['value'], $labels, $this->people()),
        ];
    }

    /**
     * Mudanças do log de atividades do quadro, lidas uma vez por rodada. Se a leitura falhar, o quadro fica sem
     * mudanças nesta rodada e o erro vai para o resumo de quem chamou.
     *
     * @return list<LogChange>
     */
    private function boardChanges(TaskBoard $board): array
    {
        if (! isset($this->changes[$board->value])) {
            $this->changes[$board->value] = [];
            $this->lastChange[$board->value] = [];
            $this->changes[$board->value] = $this->readChanges($board);
            foreach ($this->changes[$board->value] as $change) {
                $this->lastChange[$board->value][$change['itemId']][$change['field']] = $change['at'];
            }
        }

        return $this->changes[$board->value];
    }

    /**
     * A cópia local do log (que guarda o que o Monday já descartou) e o log atual, sem repetir evento, em ordem de
     * horário. Só entram os eventos que tocam um campo acompanhado, pelo mapeamento das colunas do quadro.
     *
     * @return list<LogChange>
     */
    private function readChanges(TaskBoard $board): array
    {
        $boardId = $this->boardIds[$board->value] ?? null;
        if ($boardId === null) {
            return [];
        }
        $mapper = $this->mapper($board);
        $changes = [];
        $seen = [];
        $custom = $this->customColumns[$board->value] ?? [];
        $add = function (string $logId, string $event, string $itemId, ?string $columnId, mixed $previous, mixed $value, ?string $actor, Carbon $at, array $data) use ($mapper, $custom, &$changes, &$seen): void {
            $field = $mapper->historyField($event, $columnId);
            if ($field === null && $columnId !== null && isset($custom[$columnId]) && in_array($event, MondayItemMapper::COLUMN_EVENTS, true)) {
                $field = $custom[$columnId]->historyField();
            }
            if ($field === null || $itemId === '' || isset($seen["{$logId}|{$itemId}"])) {
                return;
            }
            $seen["{$logId}|{$itemId}"] = true;
            if ($field === 'name') {
                $value ??= $data['pulse_name'] ?? null;
            }
            $changes[] = ['logId' => $logId, 'itemId' => $itemId, 'field' => $field, 'columnId' => $columnId, 'previous' => $previous, 'value' => $value, 'actor' => $actor, 'at' => $at];
        };
        $events = [...MondayItemMapper::COLUMN_EVENTS, ...MondayItemMapper::NAME_EVENTS, ...MondayItemMapper::ARCHIVE_EVENTS];

        MondayActivityEvent::query()->where('board_id', $boardId)->whereIn('event', $events)
            ->when($this->options->since, fn ($query, Carbon $since) => $query->where('occurred_at', '>=', $since))
            ->lazyById()
            ->each(fn (MondayActivityEvent $event) => $add((string) $event->monday_id, (string) $event->event, (string) $event->item_id, $event->column_id,
                $event->previous_value, $event->value, $event->user_id !== null ? (string) $event->user_id : null, $event->occurred_at, is_array($event->data) ? $event->data : []));

        $from = $this->options->since?->toIso8601ZuluString();
        $to = now()->toIso8601ZuluString();
        for ($page = 1; ; $page++) {
            if ($page > self::MAX_LOG_PAGES) {
                throw new RuntimeException('O log de atividades ultrapassou '.self::MAX_LOG_PAGES.' páginas.');
            }
            $logs = $this->client->activityLogs($this->token, $boardId, $from, $to, $page, self::LOG_PAGE_SIZE);
            foreach ($logs as $log) {
                $data = json_decode((string) ($log['data'] ?? ''), true) ?: [];
                // created_at do Monday vem em unidades de 100 ns desde a época Unix.
                $at = Carbon::createFromTimestampUTC(((int) $log['created_at']) / 10_000_000)->setTimezone(config('app.timezone'));
                foreach ($data['pulse_ids'] ?? (isset($data['pulse_id']) ? [$data['pulse_id']] : []) as $itemId) {
                    $add((string) $log['id'], (string) ($log['event'] ?? ''), (string) $itemId, isset($data['column_id']) ? (string) $data['column_id'] : null,
                        $data['previous_value'] ?? null, $data['value'] ?? null, isset($log['user_id']) ? (string) $log['user_id'] : null, $at, $data);
                }
            }
            if (count($logs) < self::LOG_PAGE_SIZE) {
                break;
            }
        }
        usort($changes, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $changes;
    }

    /**
     * Eventos já gravados das tasks: as chaves dos que vieram do Monday (importação ou sincronização) e os valores
     * gravados pelo Metrics por task e campo, para reconhecer o eco do espelho.
     *
     * @param  list<int>  $taskIds
     * @return array{0: array<string, true>, 1: array<string, list<array{0: string, 1: Carbon}>>}
     */
    private function recordedEvents(array $taskIds): array
    {
        $known = $echoes = [];
        $since = $this->options->since?->copy()->subDay();
        foreach (array_chunk($taskIds, 500) as $chunk) {
            TaskEvent::query()->whereIn('task_id', $chunk)->where('field', '!=', 'created')
                ->when($since, fn ($query, Carbon $since) => $query->where('occurred_at', '>=', $since))
                ->get(['task_id', 'field', 'to_value', 'source', 'occurred_at'])
                ->each(function (TaskEvent $event) use (&$known, &$echoes): void {
                    if (in_array($event->source, MondayMirror::SOURCES, true)) {
                        $echoes["{$event->task_id}|{$event->field}"][] = [$this->valueKey($event->to_value), $event->occurred_at];

                        return;
                    }
                    $known[$this->eventKey((int) $event->task_id, (string) $event->field, $event->occurred_at->format('Y-m-d H:i:s'), $event->to_value)] = true;
                });
        }

        return [$known, $echoes];
    }

    /**
     * @param  list<array{0: string, 1: Carbon}>  $metricsValues
     */
    private function isEcho(array $metricsValues, mixed $to, Carbon $at): bool
    {
        $key = $this->valueKey($to);
        foreach ($metricsValues as [$value, $occurredAt]) {
            if ($value === $key && $occurredAt->lessThanOrEqualTo($at) && $occurredAt->greaterThanOrEqualTo($at->copy()->subMinutes(self::ECHO_MINUTES))) {
                return true;
            }
        }

        return false;
    }

    private function eventKey(int $taskId, string $field, string $at, mixed $to): string
    {
        return "{$taskId}|{$field}|{$at}|".$this->valueKey($to);
    }

    /** Valor comparável: números iguais com ou sem casas decimais (8 e 8.0) dão a mesma chave. */
    private function valueKey(mixed $value): string
    {
        return is_int($value) || is_float($value) ? 'n:'.(float) $value : (string) json_encode($value);
    }

    /** Conversor dos valores do log do quadro, com os vínculos (sprints, épicos, tasks) já gravados. */
    private function fieldValues(TaskBoard $board): MondayFieldHistory
    {
        $tasks = Task::withTrashed()->whereNotNull('monday_item_id')->get(['id', 'monday_item_id', 'board'])
            ->mapWithKeys(fn (Task $task): array => [(string) $task->monday_item_id => ['id' => (int) $task->getKey(), 'rank' => self::BOARD_RANK[$task->board->value]]])->all();

        return new MondayFieldHistory(
            $this->monday,
            $this->mapper($board),
            $this->columnsOf($this->boardIds[$board->value]),
            $this->people(),
            Sprint::query()->whereNotNull('monday_item_id')->pluck('id', 'monday_item_id')->map(fn ($id): int => (int) $id)->all(),
            Epic::query()->whereNotNull('monday_item_id')->pluck('id', 'monday_item_id')->map(fn ($id): int => (int) $id)->all(),
            $tasks,
            self::BOARD_RANK[$board->value],
        );
    }

    /**
     * Sincronização: aplica na task os campos do Monday que mudaram, menos os que o Metrics alterou depois da última
     * alteração conhecida no Monday (esses voltam ao valor da task). Devolve os valores anterior e novo de cada campo
     * aplicado, no formato do histórico.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function pullAttributes(Task $task, array $attributes, TaskBoard $board): array
    {
        $original = $task->getAttributes();
        $task->fill($attributes);
        $pending = [];
        foreach (array_keys($task->getDirty()) as $field) {
            if (! array_key_exists($field, Task::TRACKED)) {
                continue;
            }
            $from = TaskObserver::plain($field, $original[$field] ?? null);
            $to = TaskObserver::plain($field, $task->getAttributes()[$field] ?? null);
            if ($from !== $to && $this->mondayWins($task, $field, $board)) {
                $pending[$field] = in_array($field, TaskObserver::LONG_TEXT, true) ? [null, null] : [$from, $to];

                continue;
            }
            $raw = $task->getAttributes();
            if (array_key_exists($field, $original)) {
                $raw[$field] = $original[$field];
            } else {
                unset($raw[$field]);
            }
            $task->setRawAttributes($raw);
        }

        return $pending;
    }

    /**
     * Regra de conflito da sincronização: o Monday vence, a menos que o campo tenha sido alterado no Metrics (origens
     * que o espelho leva ao Monday) depois da última alteração conhecida no Monday (log do período ou histórico já
     * importado). Quando o Metrics vence, o conflito vai para o resumo e para o log.
     */
    private function mondayWins(Task $task, string $field, TaskBoard $board): bool
    {
        $metricsAt = TaskEvent::query()->where('task_id', $task->getKey())->where('field', $field)->whereIn('source', MondayMirror::SOURCES)->max('occurred_at');
        if ($metricsAt === null) {
            return true;
        }
        $metricsAt = Carbon::parse($metricsAt);
        $known = TaskEvent::query()->where('task_id', $task->getKey())->where('field', $field)->whereIn('source', [self::SOURCE, self::PULL_SOURCE])->max('occurred_at');
        $mondayAt = collect([$this->lastChange[$board->value][(string) $task->monday_item_id][$field] ?? null, $known !== null ? Carbon::parse($known) : null])
            ->filter()->sortByDesc(fn (Carbon $at): int => $at->getTimestamp())->first();
        if ($mondayAt !== null && $mondayAt->greaterThanOrEqualTo($metricsAt)) {
            return true;
        }
        $this->conflicts[$task->getKey().'|'.$field] = true;
        $label = Task::TRACKED[$field] ?? self::RELATION_LABELS[$field] ?? $this->boardColumns->historyLabel($field) ?? $field;
        $this->report->add('conflicts', 'skipped', "Task {$task->getKey()} ({$label}): alterada no Metrics em {$metricsAt->format('d/m/Y H:i')}, depois da última alteração no Monday. Ficou o valor do Metrics.");
        Log::info('Sincronização do Monday: conflito resolvido a favor do Metrics.', [
            'task_id' => $task->getKey(), 'field' => $field, 'metrics_at' => $metricsAt->toIso8601String(), 'monday_at' => $mondayAt?->toIso8601String(),
        ]);

        return false;
    }

    /**
     * Eventos dos campos aplicados pela sincronização. Campo com mudança no log do período fica para a etapa de
     * histórico, que grava cada mudança com o horário e o autor do Monday; sem log, entra uma mudança agora.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $pending
     */
    private function recordPulled(Task $task, TaskBoard $board, array $pending): void
    {
        foreach ($pending as $field => [$from, $to]) {
            if ($this->options->runs('history') && isset($this->lastChange[$board->value][(string) $task->monday_item_id][$field])) {
                continue;
            }
            TaskEvent::query()->create([
                'task_id' => $task->getKey(), 'user_id' => null, 'field' => $field, 'from_value' => $from, 'to_value' => $to,
                'source' => $this->source, 'occurred_at' => now(),
            ]);
            $this->report->add('history', 'created');
        }
    }

    /**
     * Tasks já gravadas dos quadros escolhidos, para importar comentários, anexos ou histórico sem reler os cards.
     *
     * @return array<string, int>
     */
    private function storedTasks(): array
    {
        return Task::withTrashed()->whereIn('board', array_map(fn (TaskBoard $board): string => $board->value, $this->options->boards))
            ->whereNotNull('monday_item_id')->pluck('id', 'monday_item_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function mapper(TaskBoard $board): MondayItemMapper
    {
        $boardId = $this->boardIds[$board->value] ?? throw new RuntimeException("Quadro {$board->label()} não configurado no Monday.");

        return $this->mappers[$board->value] ??= new MondayItemMapper(
            $this->monday, $board, $this->columnsOf($boardId), $board === TaskBoard::Tasks ? $this->columnMap : [], $this->sprintBoardId, $this->epicBoardId,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function columnsOf(string $boardId): array
    {
        return $this->columns[$boardId] ??= $this->client->columns($this->token, $boardId);
    }

    private function people(): MondayPeopleDirectory
    {
        return $this->people ??= new MondayPeopleDirectory($this->client->users($this->token));
    }

    /**
     * Período de um card de sprint ou épico: a coluna de cronograma ou, sem ela, as datas de início e término.
     *
     * @param  array<string, mixed>  $item
     * @return array{0: ?string, 1: ?string}
     */
    private function period(array $item): array
    {
        $values = collect($item['column_values'] ?? []);
        $timeline = json_decode((string) ($values->first(fn (array $value): bool => ($value['type'] ?? '') === 'timeline' && filled($value['value'] ?? null))['value'] ?? ''), true);
        $date = fn (?string $id): ?string => json_decode((string) ($values->firstWhere('id', $id)['value'] ?? ''), true)['date'] ?? null;
        $valid = fn (mixed $value): ?string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : null;

        return [$valid($timeline['from'] ?? $date('sprint_start_date')), $valid($timeline['to'] ?? $date('sprint_end_date'))];
    }

    private function mime(?string $header, string $extension): string
    {
        if ($header !== null && ! in_array($header, ['application/octet-stream', 'binary/octet-stream'], true)) {
            return $header;
        }

        return MimeTypes::getDefault()->getMimeTypes(strtolower(ltrim($extension, '.')))[0] ?? 'application/octet-stream';
    }

    private function moment(string $value): Carbon
    {
        return Carbon::parse($value)->setTimezone(config('app.timezone'));
    }

    private function saveCounted(string $entity, Model $model): void
    {
        $outcome = $model->exists ? 'updated' : 'created';
        $model->save();
        $this->report->add($entity, $outcome);
    }

    /**
     * Roda uma etapa ou registro; a falha vira erro no resumo e a importação segue com o próximo.
     */
    private function attempt(string $entity, string $label, Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $exception) {
            $this->report->add($entity, 'errors', "{$label}: {$exception->getMessage()}");
        }
    }

    private function say(string $message): void
    {
        if ($this->progress !== null) {
            ($this->progress)($message);
        }
    }
}
