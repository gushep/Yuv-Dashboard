<?php

namespace Tests\Feature;

use App\Console\Commands\PullMondayTasks;
use App\Models\Epic;
use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskEvent;
use App\Models\TaskMirrorChange;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class MondayTaskImportTest extends TestCase
{
    use RefreshDatabase;

    private const TASKS_BOARD = '100';

    private const FUNNEL_BOARD = '200';

    private const BACKLOG_BOARD = '300';

    private const SPRINTS_BOARD = '400';

    private const EPICS_BOARD = '500';

    private string $taskName = 'Equipamento não mostra posição';

    private string $taskStatus = 'Em progresso';

    private string $taskPriority = 'Alta';

    private bool $customIndicatorTitles = false;

    private int $rateLimitedResponses = 0;

    /** @var list<array<string, string>> eventos do log além dos de status */
    private array $extraLogs = [];

    /** @var array<string, string> situação dos cards na consulta por id */
    private array $states = [];

    /** @var array<string, string> situação dos quadros no Monday (ativo quando ausente) */
    private array $boardStates = [];

    protected function setUp(): void
    {
        parent::setUp();
        $connection = MondayConnection::current();
        $connection->forceFill([
            'board_id' => self::TASKS_BOARD, 'roadmap_board_id' => self::FUNNEL_BOARD, 'backlog_board_id' => self::BACKLOG_BOARD, 'token' => 'token-secreto',
            'column_map' => [
                'Status' => 'task_status', 'Tipo' => 'task_type', 'Prioridade' => 'task_priority', 'Planejada' => 'planned', 'EstH' => 'estimate',
                'RealH' => 'real', 'BugProducao' => 'bug', 'Retrabalho' => 'rework', 'ValorAgregado' => 'new_feature', 'Responsavel' => 'task_owner',
                'Epico' => 'task_epic', 'Sprint' => 'task_sprint',
            ],
        ])->save();
        Http::preventStrayRequests();
        Http::fake([
            'api.monday.com/v2' => fn (Request $request) => $this->monday($request),
            'files.monday.test/*' => Http::response('conteudo-do-print', 200, ['Content-Type' => 'image/png']),
        ]);
    }

    public function test_imports_a_task_with_the_fields_mapped_from_the_monday_columns(): void
    {
        $this->artisan('metrics:import-monday', ['--only' => 'sprints,epics,items'])->assertSuccessful();

        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $this->assertSame(TaskBoard::Tasks, $task->board);
        $this->assertSame($this->taskName, $task->name);
        $this->assertSame(['Em progresso', 'Bug', 'Alta', 'Planejado'], [$task->status, $task->type, $task->priority, $task->planned]);
        $this->assertSame(['8.50', '3.25', '5.75'], [$task->estimate_hours, $task->real_hours, $task->remaining_hours]);
        $this->assertSame(['Aguardando acesso do cliente', 'Rastreamento'], [$task->impediment, $task->module]);
        $this->assertSame([true, false, true], [$task->production_bug, $task->rework, $task->new_feature]);
        $this->assertSame(['SAT 24 horas', 'Posições não aparecem no mapa', 'Mostrar a última posição'], [$task->client, $task->description, $task->requirements]);
        $this->assertSame(['2026-11-03', '2026-11-06'], [$task->starts_on->toDateString(), $task->completed_on->toDateString()]);
        $this->assertSame([['id' => '77', 'name' => 'Ana Souza'], ['id' => '88', 'name' => 'Carlos Externo']], $task->monday_people);
        $this->assertSame('2025-11-01 12:00:00', $task->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('Demanda do cliente', Task::query()->where('monday_item_id', '2001')->value('name'));
        $this->assertSame(TaskBoard::Funnel, Task::query()->where('monday_item_id', '2001')->sole()->board);
    }

    public function test_indicator_columns_use_the_configured_mapping_when_titles_are_custom(): void
    {
        $this->customIndicatorTitles = true;
        $connection = MondayConnection::current();
        $connection->update(['column_map' => [
            ...$connection->column_map,
            'RemainingH' => 'remaining', 'Impedimento' => 'impediment', 'Modulo' => 'module',
        ]]);

        $this->artisan('metrics:import-monday', ['--board' => 'tarefas', '--only' => 'items'])->assertSuccessful();

        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $this->assertSame(['5.75', 'Aguardando acesso do cliente', 'Rastreamento'], [$task->remaining_hours, $task->impediment, $task->module]);
    }

    public function test_running_twice_updates_the_same_records_without_duplicating(): void
    {
        User::factory()->create(['name' => 'Ana Souza', 'monday_user_id' => '77']);
        $this->artisan('metrics:import-monday')->assertSuccessful();
        $this->taskName = 'Equipamento não mostra posição no mapa';

        $this->artisan('metrics:import-monday')->expectsOutputToContain('Atualizados')->assertSuccessful();

        $this->assertSame(3, Task::query()->count());
        $this->assertSame([1, 1], [Sprint::query()->count(), Epic::query()->count()]);
        $this->assertSame([2, 1], [TaskComment::query()->count(), TaskAttachment::query()->count()]);
        $this->assertSame(3, TaskEvent::query()->where('field', 'created')->count());
        $this->assertSame(2, TaskEvent::query()->where('field', 'status')->count());
        $this->assertSame('Equipamento não mostra posição no mapa', Task::query()->where('monday_item_id', '1001')->value('name'));
    }

    public function test_links_the_task_to_its_demand_sprint_epic_and_assignees_with_metrics_accounts(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Souza', 'monday_user_id' => '77']);

        $this->artisan('metrics:import-monday', ['--only' => 'sprints,epics,items'])->assertSuccessful();

        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $backlog = Task::query()->where('monday_item_id', '3001')->sole();
        $this->assertSame($backlog->id, $task->demand_id);
        $this->assertSame(Task::query()->where('monday_item_id', '2001')->value('id'), $backlog->demand_id);
        $sprint = Sprint::query()->sole();
        $this->assertSame([19, '2026-11-02', '2026-11-13', true], [$sprint->number, $sprint->starts_on->toDateString(), $sprint->ends_on->toDateString(), $sprint->isCompleted()]);
        $this->assertSame([$sprint->id], $task->sprints()->pluck('sprints.id')->all());
        $this->assertSame(['Rastreamento', 'Em andamento'], [$task->epic->name, $task->epic->status]);
        $this->assertSame([$ana->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_comment_from_someone_without_a_metrics_account_keeps_the_author_name(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Souza', 'monday_user_id' => '77']);

        $this->artisan('metrics:import-monday', ['--only' => 'items,comments'])->assertSuccessful();

        $comment = TaskComment::query()->where('monday_update_id', '9001')->sole();
        $this->assertNull($comment->user_id);
        $this->assertSame('Carlos Externo', $comment->authorName());
        $this->assertSame("Olá @[Ana Souza](user:{$ana->id}), pode olhar?", $comment->body);
        $this->assertSame([$ana->id], $comment->mentions()->pluck('users.id')->all());
        $this->assertSame('2026-11-04 10:00:00', $comment->created_at->format('Y-m-d H:i:s'));
        $reply = TaskComment::query()->where('monday_update_id', '9002')->sole();
        $this->assertSame([$ana->id, null], [$reply->user_id, $reply->author_name]);
    }

    public function test_attachment_above_the_size_limit_is_skipped_and_reported(): void
    {
        $this->artisan('metrics:import-monday', ['--only' => 'items,comments,attachments'])
            ->expectsOutputToContain('Anexo "gravacao.mp4" (60.0 MB) do card 1001 acima do limite')
            ->assertSuccessful();

        $attachment = TaskAttachment::query()->sole();
        $this->assertSame(['8001', 'print.png', 'image/png', 'conteudo-do-print'], [$attachment->monday_asset_id, $attachment->name, $attachment->mime, Storage::disk('attachments')->get($attachment->path)]);
        $this->assertSame(TaskComment::query()->where('monday_update_id', '9001')->value('id'), $attachment->task_comment_id);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'gravacao'));
    }

    public function test_status_history_comes_from_the_activity_log_with_import_source(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Souza', 'monday_user_id' => '77']);

        $this->artisan('metrics:import-monday', ['--board' => 'tarefas', '--only' => 'items,history'])->assertSuccessful();

        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $events = $task->events()->get();
        $this->assertSame(['created', 'status', 'priority', 'status'], $events->pluck('field')->all());
        $this->assertSame(['import'], $events->pluck('source')->unique()->values()->all());
        $this->assertSame('2025-11-01 12:00:00', $events[0]->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame([$ana->id, 'Backlog', 'Em progresso'], [$events[1]->user_id, $events[1]->from_value, $events[1]->to_value]);
        $this->assertSame([null, 'Alta'], [$events[2]->from_value, $events[2]->to_value]);
        $this->assertSame([null, 'Em progresso', 'Implementado'], [$events[3]->user_id, $events[3]->from_value, $events[3]->to_value]);
    }

    public function test_history_has_one_event_per_field_in_the_same_format_as_the_observer(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Souza', 'monday_user_id' => '77']);
        $person = fn (int ...$ids): array => ['personsAndTeams' => array_map(fn (int $id): array => ['id' => $id, 'kind' => 'person'], $ids)];
        $linked = fn (int $id): array => ['linkedPulseIds' => [['linkedPulseId' => $id]]];
        $this->extraLogs = [
            $this->log('h1', 'task_owner', $person(88), $person(77, 88)),
            $this->log('h2', 'task_sprint', null, $linked(4001)),
            $this->log('h3', 'task_epic', null, $linked(5001)),
            $this->log('h4', 'connect', null, $linked(3001)),
            $this->log('h5', 'estimate', ['value' => '3'], ['value' => '8.5']),
            $this->log('h6', 'real', null, ['value' => '2']),
            $this->log('h_remaining', 'remaining', ['value' => '7.5'], ['value' => '5.75']),
            $this->log('h_impediment', 'impediment', ['text' => 'Sem acesso'], ['text' => 'Aguardando acesso do cliente']),
            $this->log('h_module', 'module', ['label' => ['text' => 'Cadastros']], ['label' => ['text' => 'Rastreamento']]),
            $this->log('h7', 'task_type', ['label' => ['text' => 'Melhoria']], ['label' => ['text' => 'Bug']]),
            $this->log('h8', 'planned', null, ['label' => ['text' => 'Planejado']]),
            $this->log('h9', 'bug', null, ['checked' => 'true']),
            $this->log('h10', 'starts', null, ['date' => '2026-11-03']),
            $this->log('h11', 'client', ['value' => 'SAT'], ['value' => 'SAT 24 horas']),
            $this->log('h12', 'description', ['value' => 'Antes'], ['value' => 'Depois']),
            $this->log('h13', null, ['name' => 'Nome antigo'], ['name' => $this->taskName], 'update_name', '-6'),
        ];

        $this->artisan('metrics:import-monday', ['--only' => 'sprints,epics,items,history'])->assertSuccessful();

        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $events = $task->events()->where('field', '!=', 'created')->whereNotIn('field', ['status', 'priority'])->get()->keyBy('field');
        $values = $events->map(fn (TaskEvent $event): array => [$event->from_value, $event->to_value])->all();
        $this->assertSame([
            'assignees' => [[], [$ana->id]],
            'sprints' => [[], [Sprint::query()->sole()->id]],
            'epic_id' => [null, Epic::query()->sole()->id],
            'demand_id' => [null, Task::query()->where('monday_item_id', '3001')->value('id')],
            'estimate_hours' => [3, 8.5],
            'real_hours' => [null, 2],
            'remaining_hours' => [7.5, 5.75],
            'impediment' => ['Sem acesso', 'Aguardando acesso do cliente'],
            'module' => ['Cadastros', 'Rastreamento'],
            'type' => ['Melhoria', 'Bug'],
            'planned' => [null, 'Planejado'],
            'production_bug' => [false, true],
            'starts_on' => [null, '2026-11-03'],
            'client' => ['SAT', 'SAT 24 horas'],
            'description' => [null, null],
            'name' => ['Nome antigo', $this->taskName],
        ], $values);
        $this->assertSame(['import'], $events->pluck('source')->unique()->values()->all());
        $this->assertSame([$ana->id, null], [$events['assignees']->user_id, $events['name']->user_id]);
    }

    public function test_history_is_not_duplicated_by_the_local_copy_or_a_second_run(): void
    {
        MondayActivityEvent::query()->create([
            'monday_id' => 'e1', 'board_id' => self::TASKS_BOARD, 'item_id' => '1001', 'event' => 'update_column_value', 'column_id' => 'task_status',
            'previous_value' => ['label' => ['text' => 'Backlog']], 'value' => ['label' => ['text' => 'Em progresso']], 'user_id' => '77',
            'data' => [], 'occurred_at' => '2025-11-03 16:00:00',
        ]);
        $this->extraLogs = [$this->log('h5', 'estimate', ['value' => '3'], ['value' => '8'])];

        $this->artisan('metrics:import-monday', ['--board' => 'tarefas', '--only' => 'items,history'])->assertSuccessful();
        $this->artisan('metrics:import-monday', ['--board' => 'tarefas', '--only' => 'items,history'])->assertSuccessful();

        $this->assertSame(['estimate_hours' => 1, 'priority' => 1, 'status' => 2], TaskEvent::query()->where('field', '!=', 'created')
            ->selectRaw('field, count(*) as total')->groupBy('field')->orderBy('field')->pluck('total', 'field')->map(fn ($total): int => (int) $total)->all());
    }

    public function test_cards_archived_or_deleted_on_monday_are_archived_with_the_log_time(): void
    {
        $archived = Task::factory()->create(['board' => TaskBoard::Tasks, 'monday_item_id' => '1999']);
        $deleted = Task::factory()->create(['board' => TaskBoard::Tasks, 'monday_item_id' => '1998']);
        $active = Task::factory()->create(['board' => TaskBoard::Tasks, 'monday_item_id' => '1997']);
        $this->states = ['1999' => 'archived', '1997' => 'active'];
        $this->extraLogs = [['id' => 'a1', 'event' => 'archive_pulse', 'user_id' => '77', 'created_at' => '17624448000000000', 'data' => json_encode(['pulse_id' => 1999])]];

        $this->artisan('metrics:import-monday', ['--board' => 'tarefas', '--only' => 'items,archived,history'])->assertSuccessful();

        $logTime = $this->moment('17624448000000000');
        $this->assertSame($logTime, $archived->fresh()->archived_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($deleted->fresh()->archived_at);
        $this->assertNull($active->fresh()->archived_at);
        $this->assertNull(Task::query()->where('monday_item_id', '1001')->value('archived_at'));
        $events = TaskEvent::query()->where('task_id', $archived->id)->where('field', 'archived_at')->get();
        $this->assertSame([[null, $logTime, 'import']], $events->map(fn (TaskEvent $event): array => [$event->from_value, $event->to_value, $event->source])->all());
    }

    public function test_a_board_deleted_on_monday_is_skipped_with_a_warning_and_keeps_its_imported_tasks(): void
    {
        $kept = Task::factory()->create(['board' => TaskBoard::Backlog, 'monday_item_id' => '3999']);
        $this->boardStates = [self::BACKLOG_BOARD => 'deleted'];

        $this->artisan('metrics:import-monday', ['--only' => 'items,archived'])
            ->expectsOutputToContain('Quadro Backlog ('.self::BACKLOG_BOARD.') foi excluído no Monday')
            ->assertSuccessful();

        $this->assertNull($kept->fresh()->archived_at);
        $this->assertSame(0, Task::query()->where('monday_item_id', '3001')->count());
        $this->assertSame(1, Task::query()->where('monday_item_id', '1001')->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) $request['query'], 'items_page') && ($request['variables']['board'][0] ?? null) === self::BACKLOG_BOARD);
    }

    public function test_pull_applies_monday_changes_with_monday_source_without_mirroring_back(): void
    {
        Queue::fake();
        $this->artisan('metrics:import-monday', ['--only' => 'sprints,epics,items'])->assertSuccessful();
        config(['metrics.pull_from_monday' => true, 'metrics.mirror_to_monday' => true]);
        $this->taskName = 'Equipamento sem posição';
        $this->taskStatus = 'Implementado';

        $this->artisan('metrics:pull-monday', ['--since' => '2025-11-01'])->assertSuccessful();

        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $this->assertSame([$this->taskName, 'Implementado'], [$task->name, $task->status]);
        $name = $task->events()->where('field', 'name')->sole();
        $this->assertSame(['Equipamento não mostra posição', 'Equipamento sem posição', 'monday'], [$name->from_value, $name->to_value, $name->source]);
        $status = $task->events()->where('field', 'status')->get();
        $this->assertSame([['Backlog', 'Em progresso'], ['Em progresso', 'Implementado']], $status->map(fn (TaskEvent $event): array => [$event->from_value, $event->to_value])->all());
        $this->assertSame(['monday'], $task->events()->where('field', '!=', 'created')->pluck('source')->unique()->values()->all());
        $this->assertSame(0, TaskMirrorChange::query()->count());
        Queue::assertNothingPushed();
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request->data()['query'] ?? ''), 'mutation'));
        $this->assertNotNull(Cache::get(PullMondayTasks::LAST_PULL_KEY));
    }

    public function test_pull_keeps_the_metrics_value_when_it_changed_after_monday(): void
    {
        $this->artisan('metrics:import-monday', ['--only' => 'sprints,epics,items'])->assertSuccessful();
        config(['metrics.pull_from_monday' => true]);
        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $task->update(['priority' => 'Baixa']);
        $task->forceFill(['status' => 'Backlog'])->saveQuietly();
        $task->recordEvent('status', 'Em progresso', 'Backlog', at: Carbon::parse('2025-11-01 10:00:00'));

        $this->artisan('metrics:pull-monday', ['--since' => '2025-11-01'])
            ->expectsOutputToContain("Task {$task->id} (Prioridade): alterada no Metrics")
            ->assertSuccessful();

        $task->refresh();
        $this->assertSame('Baixa', $task->priority, 'O Metrics alterou a prioridade depois do Monday e vence.');
        $this->assertSame('Em progresso', $task->status, 'O Monday alterou o status depois do Metrics e vence.');
        $this->assertSame(0, $task->events()->where('field', 'priority')->where('source', 'monday')->count());
    }

    public function test_pull_does_nothing_and_is_not_scheduled_while_the_flag_is_off(): void
    {
        config(['metrics.pull_from_monday' => false]);

        $this->artisan('metrics:pull-monday')->expectsOutputToContain('desligada')->assertSuccessful();

        Http::assertNothingSent();
        $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'metrics:pull-monday'));
        $this->assertFalse($event->filtersPass($this->app));
        config(['metrics.pull_from_monday' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }

    public function test_dry_run_reads_monday_but_writes_nothing(): void
    {
        $this->artisan('metrics:import-monday', ['--dry-run' => true])->expectsOutputToContain('nada será gravado')->assertSuccessful();

        $this->assertSame(0, Task::query()->count());
        $this->assertSame([0, 0, 0, 0], [Sprint::query()->count(), TaskComment::query()->count(), TaskAttachment::query()->count(), TaskEvent::query()->count()]);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'files.monday.test'));
    }

    public function test_rate_limited_requests_are_retried_after_waiting(): void
    {
        Sleep::fake();
        $this->rateLimitedResponses = 2;

        $this->artisan('metrics:import-monday', ['--board' => 'funil', '--only' => 'items'])->assertSuccessful();

        $this->assertSame(1, Task::query()->count());
        Sleep::assertSleptTimes(2);
    }

    public function test_invalid_step_is_rejected_without_calling_monday(): void
    {
        $this->artisan('metrics:import-monday', ['--only' => 'items,cards'])->expectsOutputToContain('Etapa inválida: cards')->assertFailed();

        Http::assertNothingSent();
    }

    private function monday(Request $request): mixed
    {
        if ($this->rateLimitedResponses > 0) {
            $this->rateLimitedResponses--;

            return Http::response(['errors' => [['message' => 'Rate limit exceeded']]], 429);
        }
        $query = (string) $request['query'];
        $board = (string) ($request['variables']['board'][0] ?? '');

        return Http::response(['data' => match (true) {
            str_contains($query, 'state: all') => ['boards' => collect($request['variables']['boards'])->map(fn (string $id): array => ['id' => $id, 'state' => $this->boardStates[$id] ?? 'active'])->all()],
            str_contains($query, 'exclude_nonactive') => ['items' => collect($request['variables']['ids'])->filter(fn (string $id): bool => isset($this->states[$id]))
                ->map(fn (string $id): array => ['id' => $id, 'state' => $this->states[$id], 'updated_at' => '2026-11-05T12:00:00Z'])->values()->all()],
            str_contains($query, 'activity_logs') => ['boards' => [['activity_logs' => $board === self::TASKS_BOARD ? $this->logs() : []]]],
            str_contains($query, 'users(') => ['users' => [['id' => '77', 'name' => 'Ana Souza'], ['id' => '88', 'name' => 'Carlos Externo']]],
            str_contains($query, '{ columns') => ['boards' => [['columns' => $this->columns($board)]]],
            str_contains($query, 'items_page') => ['boards' => [['items_page' => ['cursor' => null, 'items' => $this->items($board)]]]],
            str_contains($query, 'page: $page)') => ['items' => [['id' => '1001', 'updates' => $request['variables']['page'] === 1 && in_array('1001', $request['variables']['ids'], true) ? $this->updates() : []]]],
            str_contains($query, 'assets {') => ['items' => [['id' => '1001', 'assets' => $this->assets(), 'updates' => [['id' => '9001', 'assets' => [['id' => '8001']]]]]]],
        }]);
    }

    /**
     * @return list<array<string, string>>
     */
    private function columns(string $board): array
    {
        $relation = fn (string $id, string $title, string $linked): array => ['id' => $id, 'title' => $title, 'type' => 'board_relation', 'settings_str' => json_encode(['boardIds' => [(int) $linked]])];
        $column = fn (string $id, string $title, string $type, array $settings = []): array => ['id' => $id, 'title' => $title, 'type' => $type, 'settings_str' => json_encode((object) $settings)];

        return match ($board) {
            self::TASKS_BOARD => [
                $column('task_status', 'Status', 'status', ['labels' => ['0' => 'Backlog', '1' => 'Implementado', '2' => 'Em progresso']]),
                $column('task_type', 'Tipo', 'status'), $column('task_priority', 'Prioridade', 'status'), $column('planned', 'Planejada', 'status'),
                $column('estimate', 'Tempo Estimado', 'numbers'), $column('real', 'Tempo Real', 'numbers'),
                $column('remaining', $this->customIndicatorTitles ? 'Saldo customizado' : 'Tempo Restante Revisado', 'numbers'),
                $column('impediment', $this->customIndicatorTitles ? 'Bloqueio customizado' : 'Impedimento', 'long_text'),
                $column('module', $this->customIndicatorTitles ? 'Componente customizado' : 'Módulo', 'status'),
                $column('bug', 'Bug Produção', 'checkbox'), $column('rework', 'Retrabalho', 'checkbox'), $column('new_feature', 'Nova Funcionalidade', 'checkbox'),
                $column('description', 'Descrição', 'text'), $column('client', 'Cliente', 'text'), $column('requirements', 'Requisitos', 'text'),
                $column('starts', 'Data Inicio', 'date'), $column('completed', 'Data de Conclusão', 'date'), $column('task_owner', 'Resp.', 'people'),
                $relation('task_epic', 'Épico', self::EPICS_BOARD), $relation('task_sprint', 'Sprint', self::SPRINTS_BOARD), $relation('connect', 'Conectar quadros', self::BACKLOG_BOARD),
            ],
            self::BACKLOG_BOARD => [$column('backlog_status', 'Status', 'status'), $relation('funnel', 'Funil de Demandas', self::FUNNEL_BOARD)],
            self::FUNNEL_BOARD => [$column('funnel_status', 'Status', 'status'), $column('funnel_description', 'Descrição da demanda', 'long_text')],
            self::SPRINTS_BOARD => [$column('sprint_timeline', 'Cronograma do sprint', 'timeline'), $column('sprint_completion', 'Concluído?', 'checkbox')],
            self::EPICS_BOARD => [$column('epic_status', 'Fase', 'status')],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(string $board): array
    {
        $value = fn (string $id, string $type, ?string $text, mixed $raw = null, array $extra = []): array => ['id' => $id, 'type' => $type, 'text' => $text, 'value' => $raw === null ? null : json_encode($raw), ...$extra];
        $link = fn (string $id, string $linked, string $display = ''): array => $value($id, 'board_relation', null, null, ['linked_item_ids' => [$linked], 'display_value' => $display]);
        $item = fn (string $id, string $name, array $values): array => ['id' => $id, 'name' => $name, 'created_at' => '2025-11-01T12:00:00Z', 'updated_at' => '2026-11-05T12:00:00Z', 'creator_id' => '77', 'column_values' => $values];

        return match ($board) {
            self::TASKS_BOARD => [$item('1001', $this->taskName, [
                $value('task_status', 'status', $this->taskStatus), $value('task_type', 'status', 'Bug'), $value('task_priority', 'status', $this->taskPriority),
                $value('planned', 'status', 'Planejado'), $value('estimate', 'numbers', '8.5', '8.5'), $value('real', 'numbers', '3.25', '3.25'),
                $value('remaining', 'numbers', '5.75', '5.75'), $value('impediment', 'long_text', 'Aguardando acesso do cliente'), $value('module', 'status', 'Rastreamento'),
                $value('bug', 'checkbox', 'v', ['checked' => true]), $value('rework', 'checkbox', '', ['checked' => false]), $value('new_feature', 'checkbox', 'v', ['checked' => 'true']),
                $value('description', 'text', 'Posições não aparecem no mapa'), $value('client', 'text', ' SAT 24 horas '), $value('requirements', 'text', 'Mostrar a última posição'),
                $value('starts', 'date', '2026-11-03', ['date' => '2026-11-03']), $value('completed', 'date', '2026-11-06 11:03', ['date' => '2026-11-06', 'time' => '14:03:34']),
                $value('task_owner', 'people', 'Ana Souza, Carlos Externo', ['personsAndTeams' => [['id' => 77, 'kind' => 'person'], ['id' => 88, 'kind' => 'person'], ['id' => 5, 'kind' => 'team']]]),
                $link('task_epic', '5001', 'Rastreamento'), $link('task_sprint', '4001', 'Sprint 19'), $link('connect', '3001', 'Item do backlog'),
            ])],
            self::BACKLOG_BOARD => [$item('3001', 'Item do backlog', [$value('backlog_status', 'status', 'Pronto'), $link('funnel', '2001', 'Demanda do cliente')])],
            self::FUNNEL_BOARD => [$item('2001', 'Demanda do cliente', [$value('funnel_status', 'status', 'Aprovada'), $value('funnel_description', 'long_text', 'Cliente pediu')])],
            self::SPRINTS_BOARD => [
                $item('4001', 'Sprint 19', [$value('sprint_timeline', 'timeline', '2026-11-02 - 2026-11-13', ['from' => '2026-11-02', 'to' => '2026-11-13']), $value('sprint_completion', 'checkbox', 'v', ['checked' => true])]),
                $item('4999', 'Modelo de sprint', []),
            ],
            self::EPICS_BOARD => [$item('5001', 'Rastreamento', [$value('epic_status', 'status', 'Em andamento')])],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function updates(): array
    {
        return [[
            'id' => '9001', 'created_at' => '2026-11-04T10:00:00Z', 'creator_id' => '88', 'creator' => ['id' => '88', 'name' => 'Carlos Externo'],
            'body' => '<p>Olá <a class="user_mention_editor router" href="https://yuv.monday.com/users/77" data-mention-type="User" data-mention-id="77">@Ana Souza</a>, pode olhar?</p>',
            'replies' => [['id' => '9002', 'created_at' => '2026-11-04T11:00:00Z', 'creator_id' => '77', 'creator' => ['id' => '77', 'name' => 'Ana Souza'], 'body' => '<p>Vou ver.</p>']],
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assets(): array
    {
        return [
            ['id' => '8001', 'name' => 'print.png', 'file_extension' => '.png', 'file_size' => 1000, 'public_url' => 'https://files.monday.test/print.png', 'uploaded_by' => ['id' => '88']],
            ['id' => '8002', 'name' => 'gravacao.mp4', 'file_extension' => '.mp4', 'file_size' => 60 * 1024 * 1024, 'public_url' => 'https://files.monday.test/gravacao.mp4', 'uploaded_by' => ['id' => '88']],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function logs(): array
    {
        return [
            ['id' => 'e2', 'event' => 'batch_change_pulses_column_value', 'user_id' => '-4', 'created_at' => '17624448000000000',
                'data' => json_encode(['pulse_ids' => [1001], 'column_id' => 'task_status', 'previous_value' => ['index' => 2], 'value' => ['index' => 1]])],
            ['id' => 'e1', 'event' => 'update_column_value', 'user_id' => '77', 'created_at' => '17621856000000000',
                'data' => json_encode(['pulse_id' => 1001, 'column_id' => 'task_status', 'previous_value' => ['label' => ['text' => 'Backlog']], 'value' => ['label' => ['text' => 'Em progresso']]])],
            ['id' => 'e3', 'event' => 'update_column_value', 'user_id' => '77', 'created_at' => '17621856000000000',
                'data' => json_encode(['pulse_id' => 1001, 'column_id' => 'task_priority', 'value' => ['label' => ['text' => 'Alta']]])],
            ...$this->extraLogs,
        ];
    }

    /**
     * Evento do log no card 1001, um minuto depois do anterior criado pelo teste.
     *
     * @return array<string, string>
     */
    private function log(string $id, ?string $column, mixed $previous, mixed $value, string $event = 'update_column_value', string $user = '77'): array
    {
        static $minute = 0;
        $minute++;

        return [
            'id' => $id, 'event' => $event, 'user_id' => $user, 'created_at' => (string) ((1762200000 + $minute * 60) * 10_000_000),
            'data' => json_encode(array_filter(['pulse_id' => 1001, 'column_id' => $column, 'previous_value' => $previous, 'value' => $value], fn (mixed $item): bool => $item !== null)),
        ];
    }

    /** Horário de um created_at do log (100 ns desde a época Unix) no fuso da aplicação. */
    private function moment(string $createdAt): string
    {
        return Carbon::createFromTimestampUTC(((int) $createdAt) / 10_000_000)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
