<?php

namespace Tests\Feature;

use App\Models\Epic;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\TaskBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CutoverCheckTest extends TestCase
{
    use RefreshDatabase;

    private const TASKS_BOARD = '100';

    private const FUNNEL_BOARD = '200';

    private const BACKLOG_BOARD = '300';

    private const SPRINTS_BOARD = '400';

    private const EPICS_BOARD = '500';

    /** @var list<string> cards ativos do quadro de Tarefas no Monday */
    private array $tasksBoardItems = ['1001', '1002'];

    protected function setUp(): void
    {
        parent::setUp();
        // Já é segunda-feira em UTC, mas ainda é domingo em São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00:00', 'UTC'));
        MondayConnection::current()->forceFill([
            'board_id' => self::TASKS_BOARD, 'roadmap_board_id' => self::FUNNEL_BOARD, 'backlog_board_id' => self::BACKLOG_BOARD, 'token' => 'token-secreto',
        ])->save();
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/v2' => fn (Request $request) => $this->monday($request)]);
    }

    public function test_passes_when_the_database_matches_monday_and_only_reads_monday(): void
    {
        $this->seedReadyDatabase();
        config(['metrics.tasks_source' => 'monday']);

        $this->artisan('metrics:cutover-check')
            ->expectsOutputToContain('[OK]     Chaves: METRICS_TASKS_SOURCE=monday, METRICS_MIRROR_TO_MONDAY=false, METRICS_PULL_FROM_MONDAY=false')
            ->expectsOutputToContain('[OK]     Migrations:')
            ->expectsOutputToContain('[OK]     Opções do Funil de Demandas: status 1, tipo 0, prioridade 0.')
            ->expectsOutputToContain('[OK]     Sprint atual: Sprint 50')
            ->expectsOutputToContain('[OK]     Tasks do Tarefas: Metrics 2, Monday 2.')
            ->expectsOutputToContain('[OK]     Sprints: Metrics 1, Monday 1.')
            ->expectsOutputToContain('[OK]     Épicos: Metrics 1, Monday 1.')
            ->expectsOutputToContain('[OK]     Comentários: Metrics 2, Monday 2.')
            ->expectsOutputToContain('[OK]     Responsáveis históricos: Todos têm conta no Metrics.')
            ->expectsOutputToContain('Resultado: 0 falha(s) e 0 aviso(s).')
            ->assertSuccessful();

        Http::assertNotSent(fn (Request $request): bool => str_contains((string) $request['query'], 'mutation'));
    }

    public function test_count_difference_fails_beyond_the_tolerance_and_passes_within_it(): void
    {
        $this->seedReadyDatabase();
        $this->tasksBoardItems = ['1001', '1002', '1003', '1004'];

        $this->artisan('metrics:cutover-check', ['--skip-comments' => true])
            ->expectsOutputToContain('[FALHA]  Tasks do Tarefas: Metrics 2, Monday 4 (diferença de 50%, tolerância 2%). Rode php artisan metrics:import-monday de novo.')
            ->assertFailed();

        $this->artisan('metrics:cutover-check', ['--skip-comments' => true, '--tolerance' => '50'])
            ->expectsOutputToContain('[OK]     Tasks do Tarefas: Metrics 2, Monday 4 (diferença de 50%, tolerância 50%).')
            ->expectsOutputToContain('[AVISO]  Comentários: Não conferidos (--skip-comments).')
            ->assertSuccessful();
    }

    public function test_fails_on_pending_migration_missing_options_missing_sprint_and_unconfigured_monday(): void
    {
        DB::table('migrations')->where('migration', DB::table('migrations')->orderByDesc('id')->value('migration'))->delete();
        MondayConnection::current()->forceFill(['token' => null])->save();

        $this->artisan('metrics:cutover-check')
            ->expectsOutputToContain('[FALHA]  Migrations: 1 pendente(s)')
            ->expectsOutputToContain('[FALHA]  Opções do Backlog: status 0, tipo 0, prioridade 0. Sem status próprios: rode php artisan monday:sync-field-options.')
            ->expectsOutputToContain('[FALHA]  Sprint atual:')
            ->expectsOutputToContain('[FALHA]  Contagens no Monday: Monday não configurado (falta o token)')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_warns_about_unlinked_people_and_the_mirror_worker_without_failing(): void
    {
        $this->seedReadyDatabase();
        User::factory()->create(['name' => 'Bruna Sem Monday']);
        Task::query()->where('monday_item_id', '1002')->update(['monday_people' => json_encode([['id' => '88', 'name' => 'Carlos Externo']])]);
        config(['metrics.mirror_to_monday' => true, 'metrics.tasks_source' => 'metrics', 'queue.default' => 'database']);

        $this->artisan('metrics:cutover-check')
            ->expectsOutputToContain('[AVISO]  Usuários: 1 de 2 ligado(s) ao Monday. Sem ligação (não viram responsáveis no espelho): Bruna Sem Monday.')
            ->expectsOutputToContain('[AVISO]  Responsáveis históricos: 1 sem conta no Metrics (aparecem só pelo nome): Carlos Externo.')
            ->expectsOutputToContain('[AVISO]  Espelho: Ligado com a fila database: precisa de um worker')
            ->expectsOutputToContain('[OK]     Pendências do espelho: 0 na fila e 0 com falha.')
            ->expectsOutputToContain('Resultado: 0 falha(s) e 3 aviso(s).')
            ->assertSuccessful();
    }

    public function test_invalid_source_key_fails(): void
    {
        $this->seedReadyDatabase();
        config(['metrics.tasks_source' => 'planilha']);

        $this->artisan('metrics:cutover-check', ['--skip-comments' => true])
            ->expectsOutputToContain('[FALHA]  Chaves: METRICS_TASKS_SOURCE=planilha')
            ->assertFailed();
    }

    public function test_pending_assignments_fail_without_writes_and_pass_after_the_backfill(): void
    {
        $this->seedReadyDatabase();
        $ana = User::query()->where('monday_user_id', '77')->firstOrFail();
        User::factory()->create(['name' => 'Bruno', 'monday_user_id' => '88']);
        $task = Task::query()->where('monday_item_id', '1001')->firstOrFail();
        $task->assignees()->detach();
        $task->update(['monday_people' => [['id' => '77', 'name' => 'Ana Souza'], ['id' => '88', 'name' => 'Bruno']]]);
        Task::query()->where('monday_item_id', '1002')->update(['monday_people' => json_encode([['id' => '88', 'name' => 'Bruno']])]);
        $events = DB::table('task_events')->count();

        $this->artisan('metrics:cutover-check')
            ->expectsOutputToContain('[FALHA]  Atribuições locais: 3 vínculo(s) pendente(s) em task_user para 2 conta(s): Ana Souza (1 task(s)), Bruno (2 task(s)). Rode php artisan metrics:link-assignees.')
            ->assertFailed();

        $this->assertDatabaseCount('task_user', 0);
        $this->assertSame($events, DB::table('task_events')->count());
        $this->assertDatabaseMissing('task_user', ['task_id' => $task->id, 'user_id' => $ana->id]);

        $this->artisan('metrics:link-assignees')->assertSuccessful();
        $this->artisan('metrics:cutover-check')
            ->expectsOutputToContain('[OK]     Atribuições locais: Nenhum vínculo pendente para contas ligadas ao Monday.')
            ->assertSuccessful();
        $this->assertDatabaseCount('task_user', 3);
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) $request['query'], 'mutation'));
    }

    #[DataProvider('localAssignmentSources')]
    public function test_local_assignment_decisions_do_not_block_cutover(string $source): void
    {
        $this->seedReadyDatabase();
        $task = Task::query()->where('monday_item_id', '1001')->firstOrFail();
        $user = User::query()->where('monday_user_id', '77')->firstOrFail();
        $task->assignees()->detach();
        $task->recordEvent('assignees', [$user->id], [], $user, source: $source);
        $events = $task->events()->count();

        $this->artisan('metrics:cutover-check')
            ->expectsOutputToContain('[OK]     Atribuições locais: Nenhum vínculo pendente para contas ligadas ao Monday.')
            ->assertSuccessful();

        $this->assertDatabaseCount('task_user', 0);
        $this->assertSame($events, $task->events()->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) $request['query'], 'mutation'));
    }

    /** @return array<string, array{string}> */
    public static function localAssignmentSources(): array
    {
        return ['metrics' => ['metrics'], 'form' => ['form'], 'automation' => ['automation']];
    }

    public function test_missing_connection_fails_without_creating_configuration_or_calling_monday(): void
    {
        $this->seedReadyDatabase();
        MondayConnection::query()->delete();

        $this->artisan('metrics:cutover-check')
            ->expectsOutputToContain('[FALHA]  Contagens no Monday: Conexão do Monday não cadastrada: contagens não conferidas.')
            ->assertFailed();

        $this->assertDatabaseCount('monday_connections', 0);
        Http::assertNothingSent();
    }

    private function seedReadyDatabase(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Souza', 'monday_user_id' => '77']);
        foreach (TaskBoard::cases() as $board) {
            TaskFieldOption::factory()->create(['board' => $board->value, 'label' => 'Backlog']);
        }
        Sprint::factory()->create([
            'number' => 50,
            'name' => 'Sprint 50',
            'monday_item_id' => '4001',
            'starts_on' => '2026-12-02',
            'ends_on' => '2026-12-06',
        ]);
        Epic::factory()->create(['monday_item_id' => '5001']);
        $task = Task::factory()->create(['monday_item_id' => '1001', 'monday_people' => [['id' => '77', 'name' => 'Ana Souza']]]);
        $task->assignees()->attach($ana);
        Task::factory()->create(['monday_item_id' => '1002']);
        Task::factory()->inBoard(TaskBoard::Funnel)->create(['monday_item_id' => '2001']);
        Task::factory()->inBoard(TaskBoard::Backlog)->create(['monday_item_id' => '3001']);
        Task::factory()->create(['monday_item_id' => '1099', 'archived_at' => now()]);
        Task::factory()->create();
        TaskComment::factory()->for($task)->for($ana)->create(['monday_update_id' => '9001']);
        TaskComment::factory()->for($task)->for($ana)->create(['monday_update_id' => '9002']);
        TaskComment::factory()->for($task)->for($ana)->create();
    }

    private function monday(Request $request): mixed
    {
        $query = (string) $request['query'];
        $board = (string) ($request['variables']['board'][0] ?? '');
        $item = fn (string $id, string $name = 'Card'): array => ['id' => $id, 'name' => $name, 'column_values' => []];

        return Http::response(['data' => match (true) {
            str_contains($query, '{ columns') => ['boards' => [['columns' => $board === self::TASKS_BOARD ? [
                ['id' => 'task_sprint', 'title' => 'Sprint', 'type' => 'board_relation', 'settings_str' => json_encode(['boardIds' => [(int) self::SPRINTS_BOARD]])],
                ['id' => 'task_epic', 'title' => 'Épico', 'type' => 'board_relation', 'settings_str' => json_encode(['boardIds' => [(int) self::EPICS_BOARD]])],
            ] : []]]],
            str_contains($query, 'items_page') => ['boards' => [['items_page' => ['cursor' => null, 'items' => match ($board) {
                self::TASKS_BOARD => array_map($item, $this->tasksBoardItems),
                self::FUNNEL_BOARD => [$item('2001')],
                self::BACKLOG_BOARD => [$item('3001')],
                self::SPRINTS_BOARD => [$item('4001', 'Sprint 50'), $item('4999', 'Modelo de sprint')],
                self::EPICS_BOARD => [$item('5001', 'Rastreamento')],
            }]]]],
            str_contains($query, 'page: $page)') => ['items' => collect($request['variables']['ids'])->map(fn (string $id): array => [
                'id' => $id,
                'updates' => $id === '1001' && $request['variables']['page'] === 1 ? [['id' => '9001', 'body' => 'Oi', 'replies' => [['id' => '9002', 'body' => 'Olá']]]] : [],
            ])->values()->all()],
        }]);
    }
}
