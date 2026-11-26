<?php

namespace Tests\Feature;

use App\Mcp\Tools\ArchiveTaskTool;
use App\Mcp\Tools\CommentTaskTool;
use App\Mcp\Tools\CreateTaskTool;
use App\Mcp\Tools\OpenImpedimentTool;
use App\Mcp\Tools\ReopenImpedimentTool;
use App\Mcp\Tools\ResolveImpedimentTool;
use App\Mcp\Tools\TaskOptionsTool;
use App\Mcp\Tools\UpdateTaskTool;
use App\Models\DailyAction;
use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use App\Services\MondaySnapshotService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server;
use Tests\TestCase;

/**
 * Quadro de Tarefas 123 com Status, Tipo, Prioridade, Responsável, Sprint (ligada ao cronograma 555), Estimativa e um
 * espelho. O card 901 é do quadro de Tarefas; o 999 é de um quadro que o Metrics não usa.
 */
class McpTaskToolsTest extends TestCase
{
    use RefreshDatabase;

    private const CARD_TOOLS = [TaskOptionsTool::class, CreateTaskTool::class, UpdateTaskTool::class, CommentTaskTool::class, ArchiveTaskTool::class];

    private const IMPEDIMENT_TOOLS = [OpenImpedimentTool::class, ResolveImpedimentTool::class, ReopenImpedimentTool::class];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-12 09:30', 'America/Sao_Paulo'));
        $connection = MondayConnection::current();
        $connection->forceFill(['board_id' => '123', 'token' => 'token-secreto', 'column_map' => ['Sprint' => 'task_sprint', 'Status' => 'task_status', 'Planejada' => 'planned']])->save();
        Cache::put(MondaySnapshotService::CACHE_KEY, [
            'syncedAt' => now()->toIso8601String(),
            'rows' => [['Id' => '901', 'Url' => 'https://monday.com/boards/123/pulses/901', 'Nome' => 'Relatório de jornada', 'Status' => 'Parado', 'Sprint' => 20]],
            'sprints' => [['number' => 20, 'name' => 'Sprint 20', 'start' => '2026-11-10', 'end' => '2026-11-21', 'source' => '']],
            'sprintItems' => ['9020' => 20],
        ], 3600);
        Http::preventStrayRequests();
    }

    public function test_card_tools_need_the_update_cards_permission_and_impediment_tools_the_daily_screen(): void
    {
        $reader = User::factory()->withScreens(Screen::RawData, Screen::Dashboard)->create();

        TaskToolsTestServer::actingAs($reader)->tools()->assertNotRegistered([...self::CARD_TOOLS, ...self::IMPEDIMENT_TOOLS]);
        TaskToolsTestServer::actingAs($reader)->tool(UpdateTaskTool::class, ['item_id' => '901', 'fields' => ['Status' => 'Implementado']])->assertHasErrors();
        TaskToolsTestServer::actingAs($reader)->tool(OpenImpedimentTool::class, ['description' => 'Sem acesso'])->assertHasErrors();
        TaskToolsTestServer::actingAs($this->editor())->tools()->assertRegistered([...self::CARD_TOOLS, ...self::IMPEDIMENT_TOOLS]);
        Http::assertNothingSent();
        $this->assertSame(0, DailyAction::query()->count());
    }

    public function test_task_options_bring_the_editable_fields_with_labels_people_sprints_and_format(): void
    {
        $this->fakeMonday();

        TaskToolsTestServer::actingAs($this->editor())->tool(TaskOptionsTool::class)->assertOk()
            ->assertSee(['"nome":"Tarefas"', '"title":"Prioridade"', '"options":["Alta","Média"]', '"name":"Ana Souza"', '"name":"Sprint 20"', 'número (ex.: 8 ou 2.5)'])
            ->assertDontSee('"mirror"');
    }

    public function test_create_task_creates_the_card_with_fields_by_title_or_id_and_signs_it(): void
    {
        $this->fakeMonday();

        TaskToolsTestServer::actingAs($this->editor())->tool(CreateTaskTool::class, [
            'name' => 'Exportar jornada em PDF',
            'fields' => ['Status' => 'Implementado', 'prio' => 'Alta', 'Sprint' => ['9021'], 'Planejada' => 'Planejada', 'Estimativa' => '8', 'Responsável' => ['11']],
        ])->assertOk()->assertSee(['"created":true', '"id":"801"', 'monday.com/boards/123/pulses/801', '"defaults":[]']);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains((string) $request['query'], 'create_item')) {
                return false;
            }
            $this->assertSame(['123', 'Exportar jornada em PDF'], [$request['variables']['board'], $request['variables']['name']]);
            // Os campos enviados prevalecem sobre os padrões (sprint ativa, Backlog e não planejado).
            $this->assertSame([
                'task_status' => ['label' => 'Implementado'], 'prio' => ['label' => 'Alta'], 'task_sprint' => ['item_ids' => [9021]],
                'planned' => ['label' => 'Planejada'], 'est_col' => '8', 'people' => ['personsAndTeams' => [['id' => 11, 'kind' => 'person']]],
            ], json_decode($request['variables']['values'], true));

            return true;
        });
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'create_update')
            && str_contains($request['variables']['body'], 'Enviado por Carla Editora pelo Yuv Sprint Metrics'));
        $this->assertTrue(Cache::has(MondaySnapshotService::CACHE_KEY.'-stale'));
    }

    public function test_create_task_without_fields_enters_the_active_sprint_in_backlog_as_unplanned(): void
    {
        $this->fakeMonday();

        TaskToolsTestServer::actingAs($this->editor())->tool(CreateTaskTool::class, ['name' => 'Ajustar filtro de alarmes'])
            ->assertOk()->assertSee('"defaults":["Status","Sprint","Planejada"]');

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'create_item')
            && json_decode($request['variables']['values'], true) === [
                'task_status' => ['label' => 'Backlog'], 'task_sprint' => ['item_ids' => [9020]], 'planned' => ['label' => 'Não Planejado'],
            ]);
    }

    public function test_update_task_changes_several_fields_and_the_name_in_one_change(): void
    {
        $this->fakeMonday();

        TaskToolsTestServer::actingAs($this->editor())->tool(UpdateTaskTool::class, [
            'item_id' => '901', 'fields' => ['name' => 'Relatório de jornada v2', 'Status' => 'Implementado', 'Estimativa' => ''],
        ])->assertOk()->assertSee(['"saved":true', 'Nome', 'Status', 'Estimativa']);

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'change_multiple_column_values')
            && json_decode($request['variables']['values'], true) === ['name' => 'Relatório de jornada v2', 'task_status' => ['label' => 'Implementado'], 'est_col' => null]);
    }

    public function test_invalid_fields_and_cards_of_other_boards_are_refused_without_changing_anything(): void
    {
        $this->fakeMonday();
        $editor = $this->editor();

        TaskToolsTestServer::actingAs($editor)->tool(UpdateTaskTool::class, ['item_id' => '901', 'fields' => ['Status' => 'Pronto', 'Prioridade' => 'Alta']])
            ->assertHasErrors(['Status: opção inexistente neste quadro.']);
        TaskToolsTestServer::actingAs($editor)->tool(UpdateTaskTool::class, ['item_id' => '901', 'fields' => ['Espelho' => 'x']])
            ->assertHasErrors(['O campo Espelho é calculado pelo Monday e não pode ser alterado pelo dashboard.']);
        TaskToolsTestServer::actingAs($editor)->tool(ArchiveTaskTool::class, ['item_id' => '999'])->assertHasErrors(['Card não encontrado no quadro configurado.']);
        TaskToolsTestServer::actingAs($editor)->tool(CreateTaskTool::class, ['name' => 'Novo', 'fields' => ['Cor favorita' => 'azul']])
            ->assertHasErrors(['Coluna não encontrada neste quadro: Cor favorita.']);

        Http::assertNotSent(fn (Request $request): bool => str_starts_with((string) $request['query'], 'mutation'));
    }

    public function test_comment_task_posts_a_signed_comment_and_archive_task_archives_the_card(): void
    {
        $this->fakeMonday();
        $editor = $this->editor();

        TaskToolsTestServer::actingAs($editor)->tool(CommentTaskTool::class, ['item_id' => '901', 'text' => 'Validado em homologação.'])
            ->assertOk()->assertSee('"updateId":"5001"');
        TaskToolsTestServer::actingAs($editor)->tool(ArchiveTaskTool::class, ['item_id' => '901'])
            ->assertOk()->assertSee(['"archived":true', 'Relatório de jornada']);

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'create_update')
            && str_contains($request['variables']['body'], 'Validado em homologação.') && str_contains($request['variables']['body'], 'Carla Editora'));
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'archive_item') && $request['variables']['item'] === '901');
    }

    public function test_impediment_opens_on_today_daily_with_responsible_and_card_then_resolves_and_reopens(): void
    {
        $this->fakeMonday();
        $editor = $this->editor();
        $bruno = User::factory()->create(['name' => 'Bruno Lima', 'email' => 'bruno@example.com']);

        TaskToolsTestServer::actingAs($editor)->tool(OpenImpedimentTool::class, ['description' => 'Sem acesso ao ambiente', 'responsible' => 'bruno', 'item_id' => '901'])
            ->assertOk()->assertSee(['"opened":true', '"sprint":20', '"name":"Bruno Lima"', '"noticeStatus":"published"']);
        $action = DailyAction::query()->sole();
        $this->assertSame([20, $bruno->id, '901', '2026-11-12'], [$action->sprint, $action->responsible_id, $action->item_id, $action->daily->date->toDateString()]);

        TaskToolsTestServer::actingAs($editor)->tool(ResolveImpedimentTool::class, ['action_id' => $action->id, 'resolution' => 'Acesso liberado pela Infra.'])
            ->assertOk()->assertSee(['"resolved":true', '"status":"done"', '"publishStatus":"published"']);
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'create_update')
            && str_contains($request['variables']['body'], 'RESOLUÇÃO DE PENDÊNCIA') && str_contains($request['variables']['body'], 'Acesso liberado pela Infra.'));

        TaskToolsTestServer::actingAs($editor)->tool(ReopenImpedimentTool::class, ['action_id' => $action->id])
            ->assertOk()->assertSee(['"reopened":true', '"status":"pending"']);
    }

    public function test_impediment_responsible_must_match_one_person_and_the_action_must_exist(): void
    {
        $editor = $this->editor();
        User::factory()->create(['name' => 'Bruno Lima']);
        User::factory()->create(['name' => 'Bruna Costa']);

        TaskToolsTestServer::actingAs($editor)->tool(OpenImpedimentTool::class, ['description' => 'Bloqueio', 'responsible' => 'brun'])
            ->assertHasErrors(['Mais de uma pessoa com esse nome. Pessoas cadastradas no Metrics: Bruna Costa, Bruno Lima.']);
        TaskToolsTestServer::actingAs($editor)->tool(ResolveImpedimentTool::class, ['action_id' => 999, 'resolution' => 'x'])
            ->assertHasErrors(['Impedimento não encontrado.']);
        $this->assertSame(0, DailyAction::query()->count());
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData, Screen::DailyScrum)->canUpdateItems()->create(['name' => 'Carla Editora']);
    }

    /**
     * Monday falso: responde cada consulta e alteração pelo que ela pede.
     */
    private function fakeMonday(): void
    {
        $status = fn (string $id, string $title, array $labels): array => ['id' => $id, 'title' => $title, 'type' => 'status', 'settings_str' => json_encode(['labels' => $labels])];
        $columns = [
            $status('task_status', 'Status', ['0' => 'Backlog', '1' => 'Implementado']),
            $status('prio', 'Prioridade', ['0' => 'Alta', '1' => 'Média']),
            $status('planned', 'Planejada', ['0' => 'Planejada', '1' => 'Não Planejado']),
            ['id' => 'people', 'title' => 'Responsável', 'type' => 'people', 'settings_str' => '{}'],
            ['id' => 'task_sprint', 'title' => 'Sprint', 'type' => 'board_relation', 'settings_str' => json_encode(['boardIds' => [555]])],
            ['id' => 'est_col', 'title' => 'Estimativa', 'type' => 'numbers', 'settings_str' => '{}'],
            ['id' => 'mirror', 'title' => 'Espelho', 'type' => 'mirror', 'settings_str' => '{}'],
        ];
        Http::fake(['api.monday.com/v2' => function (Request $request) use ($columns) {
            $query = (string) $request['query'];
            $variables = (array) ($request['variables'] ?? []);
            $itemId = (string) ($variables['ids'][0] ?? $variables['item'] ?? '');
            $data = match (true) {
                str_contains($query, 'create_item') => ['create_item' => ['id' => '801', 'url' => 'https://monday.com/boards/123/pulses/801']],
                str_contains($query, 'change_multiple_column_values') => ['change_multiple_column_values' => ['id' => $itemId]],
                str_contains($query, 'create_update') => ['create_update' => ['id' => '5001']],
                str_contains($query, 'archive_item') => ['archive_item' => ['id' => $itemId]],
                str_contains($query, 'users(') => ['users' => [['id' => '11', 'name' => 'Ana Souza', 'enabled' => true]]],
                str_contains($query, 'items_page') => ['boards' => [['items_page' => ['items' => [['id' => '9020', 'name' => 'Sprint 20']]]]]],
                str_contains($query, 'boards(ids: $board)') => ['boards' => [['columns' => $columns]]],
                str_contains($query, 'items(ids') => ['items' => [[
                    'id' => $itemId, 'name' => 'Relatório de jornada',
                    'board' => ['id' => $itemId === '999' ? '777' : '123', 'name' => 'Tarefas', 'columns' => $columns],
                ]]],
            };

            return Http::response(['data' => $data]);
        }]);
    }
}

class TaskToolsTestServer extends Server
{
    protected array $tools = [
        TaskOptionsTool::class, CreateTaskTool::class, UpdateTaskTool::class, CommentTaskTool::class, ArchiveTaskTool::class,
        OpenImpedimentTool::class, ResolveImpedimentTool::class, ReopenImpedimentTool::class,
    ];
}
