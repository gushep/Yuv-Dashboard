<?php

namespace Tests\Feature;

use App\Mcp\Support\BoardCatalog;
use App\Mcp\Tools\BoardItemsTool;
use App\Mcp\Tools\BoardsTool;
use App\Mcp\Tools\BoardSummaryTool;
use App\Mcp\Tools\ClientReportTool;
use App\Models\User;
use App\Screen;
use App\Services\MondayService;
use App\Support\TaskStatuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Concerns\SprintHistoryScenario;
use Tests\TestCase;

/**
 * Cenário: o card do Funil "Relatório de frota ACME" (301, cliente ACME, criado antes da Sprint 16) está ligado ao 401 do
 * Backlog pela coluna de relação e foi para o Tarefas como 501 "(copy)", sem cliente, nas sprints 16 e 17. O 502 é
 * suporte da ACME, o 503 é da ACME mas só da Sprint 15, o 504 não tem cliente. No Funil, 302 é antigo e sem vínculo e
 * 303 (Beta) foi criado durante a Sprint 16.
 */
class McpBoardQueryToolsTest extends TestCase
{
    use RefreshDatabase;
    use SprintHistoryScenario;

    private const TOOLS = [BoardsTool::class, BoardItemsTool::class, BoardSummaryTool::class, ClientReportTool::class];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-07 15:00:00');
        $this->configureScenarioConnection()->forceFill(['roadmap_board_id' => '999', 'backlog_board_id' => '888'])->save();
        config(['mcp.freshness_seconds' => 300]);
        Cache::forever('monday-sync-1', $this->tasks());
        Cache::forever('monday-board-tab-roadmap', $this->tab('999', 'Funil de Demandas', [
            $this->demand('301', 'Relatório de frota ACME', 'ACME', 'Adicionado no backlog', '2026-08-01T10:00:00Z', ['401']),
            $this->demand('302', 'Integração antiga', 'ACME', 'Novo', '2026-07-01T10:00:00Z'),
            $this->demand('303', 'Nova integração Beta', 'Beta', 'Novo', '2026-09-20T10:00:00Z'),
        ]));
        Cache::forever('monday-board-tab-backlog', $this->tab('888', 'Backlog', [
            $this->demand('401', 'Relatório de frota ACME', 'ACME', 'Falta Escopo', '2026-08-05T10:00:00Z', ['301']),
        ]));
        Http::preventStrayRequests();
    }

    public function test_board_tools_are_hidden_from_who_does_not_have_the_tasks_screen(): void
    {
        BoardToolsTestServer::actingAs(User::factory()->withScreens(Screen::Dashboard)->create())->tools()->assertNotRegistered(self::TOOLS);
        BoardToolsTestServer::actingAs(User::factory()->withScreens(Screen::RawData)->create())->tools()->assertRegistered(self::TOOLS);
    }

    public function test_board_items_pages_through_every_card_with_a_cursor_tied_to_the_data(): void
    {
        $first = $this->data(BoardItemsTool::class, ['boards' => ['tarefas'], 'page_size' => 3, 'fields' => ['name', 'client']]);
        $this->assertSame(4, $first['total']);
        $this->assertSame(['501', '502', '503'], array_column($first['items'], 'id'));
        $this->assertSame(['board', 'id', 'name', 'client'], array_keys($first['items'][0]));
        $this->assertFalse($first['sincronizacao']['tarefas']['stale']);

        $second = $this->data(BoardItemsTool::class, ['boards' => ['tarefas'], 'page_size' => 3, 'fields' => ['name', 'client'], 'cursor' => $first['nextCursor']]);
        $this->assertSame(['504'], array_column($second['items'], 'id'));
        $this->assertNull($second['nextCursor']);

        Cache::forever('monday-sync-1', [...$this->tasks(), 'syncedAt' => now()->addMinute()->toIso8601String()]);
        $this->rpc(BoardItemsTool::class, ['boards' => ['tarefas'], 'page_size' => 3, 'fields' => ['name', 'client'], 'cursor' => $first['nextCursor']])
            ->assertHasErrors(['Os dados mudaram desde a página anterior']);
        $this->rpc(BoardItemsTool::class, ['cursor' => 'lixo'])->assertHasErrors(['Cursor inválido']);
    }

    public function test_board_items_filters_and_links_cards_of_the_same_demand(): void
    {
        $withoutClient = $this->data(BoardItemsTool::class, ['client' => 'sem cliente informado']);
        $this->assertSame(['501', '504'], array_column($withoutClient['items'], 'id'));

        $acme = $this->data(BoardItemsTool::class, ['search' => 'frota']);
        $this->assertSame(['301', '401', '501'], array_column($acme['items'], 'id'));
        $this->assertSame(['301'], array_values(array_unique(array_column($acme['items'], 'demandId'))));
        $this->assertSame([16, 17], $acme['items'][2]['sprints']);
        $this->assertSame('andamento', $acme['items'][2]['statusGroup']);

        $sprint17 = $this->data(BoardItemsTool::class, ['sprint_from' => 17]);
        $this->assertSame(['501', '502', '504'], array_column($sprint17['items'], 'id'));
    }

    public function test_board_summary_groups_on_the_server_without_adding_boards_as_demands(): void
    {
        $summary = $this->data(BoardSummaryTool::class, ['group_by' => ['board', 'status_group']]);

        $this->assertSame(8, $summary['totalCards']);
        $this->assertSame(6, $summary['totalDemands']);
        $funnelPending = collect($summary['groups'])->firstWhere('group', ['board' => 'funil', 'status_group' => 'pendente']);
        $this->assertSame(2, $funnelPending['cards']);
        $this->rpc(BoardSummaryTool::class, ['group_by' => ['cor']])->assertHasErrors(['Dimensão inválida']);
    }

    public function test_client_report_consolidates_each_client_since_the_sprint(): void
    {
        $report = $this->data(ClientReportTool::class, ['since_sprint' => 16]);
        $clients = collect($report['clientes'])->keyBy('cliente');

        $this->assertSame(['ACME', 'Beta', 'Sem cliente informado'], $clients->keys()->all());
        $acme = $clients['ACME'];
        $this->assertSame(1, $acme['funil']['total']);
        $this->assertSame(1, $acme['funil']['concluido']);
        $this->assertSame(1, $acme['backlog']['planejado']);
        $this->assertSame(1, $acme['tarefas']['andamento']);
        $this->assertSame(1, $acme['suporte']['andamento']);
        $this->assertSame(['funil' => 1, 'backlog' => 1, 'tarefas' => 2], $acme['totaisPorQuadro']);
        $this->assertSame(2, $acme['demandasUnicas']);
        $this->assertSame(1, $acme['clienteHerdado']);
        $this->assertSame(1, $clients['Beta']['funil']['pendente']);
        $this->assertSame(1, $clients['Sem cliente informado']['tarefas']['planejado']);
        $this->assertSame('2026-09-14', $report['inicioDaSprint']);

        $this->assertSame(['ACME', 'Beta'], array_column($this->data(ClientReportTool::class, ['include_without_client' => false])['clientes'], 'cliente'));
        $this->rpc(ClientReportTool::class, ['since_sprint' => 40])->assertHasErrors(['A Sprint 40 não está no quadro de sprints']);
    }

    public function test_board_older_than_five_minutes_is_refreshed_before_the_answer(): void
    {
        Cache::forever('monday-board-tab-roadmap', [...Cache::get('monday-board-tab-roadmap'), 'syncedAt' => now()->subMinutes(10)->toIso8601String()]);
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['boards' => [[
            'name' => 'Funil de Demandas',
            'columns' => [['id' => 'cli', 'title' => 'Cliente', 'type' => 'text', 'settings_str' => '{}']],
            'items_page' => ['cursor' => null, 'items' => [[
                'id' => '305', 'name' => 'Demanda nova', 'url' => '', 'created_at' => '2026-10-07T12:00:00Z', 'group' => ['title' => 'Backlog Forms'],
                'column_values' => [['id' => 'cli', 'text' => 'Gama', 'type' => 'text']],
            ]]],
        ]]]])]);

        $items = $this->data(BoardItemsTool::class, ['boards' => ['funil']]);

        $this->assertSame(['305'], array_column($items['items'], 'id'));
        $this->assertSame('Gama', $items['items'][0]['client']);
        $this->assertTrue($items['sincronizacao']['funil']['refreshTriggered']);
        $this->assertSame('fresh', $items['sincronizacao']['funil']['status']);
    }

    public function test_failed_refresh_answers_with_the_saved_data_marked_as_stale(): void
    {
        Cache::forever('monday-board-tab-roadmap', [...Cache::get('monday-board-tab-roadmap'), 'syncedAt' => now()->subMinutes(10)->toIso8601String()]);
        Http::fake(['api.monday.com/v2' => Http::response('erro', 500)]);

        $items = $this->data(BoardItemsTool::class, ['boards' => ['funil']]);

        $this->assertSame(3, $items['total']);
        $this->assertTrue($items['sincronizacao']['funil']['stale']);
        $this->assertSame(600, $items['sincronizacao']['funil']['ageSeconds']);
        $this->assertStringContainsString('A atualização no Monday falhou', $items['sincronizacao']['funil']['reason']);
    }

    public function test_status_groups_follow_the_twelve_official_statuses(): void
    {
        $groups = array_map(fn (string $status): string => BoardCatalog::statusGroup('tarefas', $status), TaskStatuses::OFFICIAL);

        $this->assertSame([
            'pendente', 'pendente', 'pendente', 'planejado', 'planejado', 'planejado',
            'planejado', 'andamento', 'andamento', 'andamento', 'concluido', 'removido',
        ], $groups);
        $this->assertSame('pendente', BoardCatalog::statusGroup('funil', ''));
    }

    public function test_status_groups_read_old_names_by_their_official_status(): void
    {
        $this->assertSame('pendente', BoardCatalog::statusGroup('funil', 'Aguardando Validação'));
        $this->assertSame('concluido', BoardCatalog::statusGroup('funil', 'Adicionado no backlog'));
        $this->assertSame('planejado', BoardCatalog::statusGroup('backlog', 'Preparado'));
        $this->assertSame('andamento', BoardCatalog::statusGroup('tarefas', 'QA - Reprovado'));
        $this->assertSame('andamento', BoardCatalog::statusGroup('tarefas', 'Aguardando Deploy'));
        $this->assertSame('removido', BoardCatalog::statusGroup('tarefas', 'Descontinuado'));
        $this->assertSame('planejado', BoardCatalog::statusGroup('tarefas', 'Pronto para começar'));
        $this->assertSame('removido', BoardCatalog::statusGroup('funil', 'Recusado'));
    }

    public function test_sync_keeps_the_creation_date_and_the_demand_links_but_not_the_sprint_relation(): void
    {
        $converted = app(MondayService::class)->convertItems([[
            'id' => '501', 'name' => 'Card', 'url' => '', 'created_at' => '2026-09-15T10:00:00Z',
            'column_values' => [
                ['id' => 'sprint', 'text' => 'Sprint 17', 'type' => 'board_relation', 'display_value' => 'Sprint 17', 'linked_item_ids' => ['9017']],
                ['id' => 'conectar', 'text' => '', 'type' => 'board_relation', 'display_value' => 'Relatório', 'linked_item_ids' => ['301']],
            ],
        ]], ['Sprint' => 'sprint']);

        $this->assertSame('2026-09-15T10:00:00Z', $converted['rows'][0]['CriadoEm']);
        $this->assertSame(['301'], $converted['rows'][0]['Links']);
    }

    /**
     * @return array<string, mixed>
     */
    private function tasks(): array
    {
        $row = fn (string $id, string $name, int $sprint, string $status, string $client, string $type = 'Melhoria'): array => [
            'Id' => $id, 'Url' => '', 'Nome' => $name, 'Responsavel' => 'Ana Souza', 'Status' => $status, 'Prioridade' => 'Média',
            'Tipo' => $type, 'Sprint' => $sprint, 'EstH' => 4.0, 'RealH' => 2.0, 'Cliente' => $client, 'CriadoEm' => '2026-09-01T10:00:00Z', 'Links' => [],
        ];

        return [
            ...$this->scenarioSnapshot(),
            'rows' => [
                $row('501', 'Relatório de frota ACME (copy)', 16, 'QA - Testes', ''),
                $row('501', 'Relatório de frota ACME (copy)', 17, 'QA - Testes', ''),
                $row('502', 'Erro no login', 17, 'Em progresso', 'ACME', 'Suporte'),
                $row('503', 'Ajuste antigo', 15, 'Implementado', 'ACME'),
                $row('504', 'Tarefa interna', 17, 'Backlog', ''),
            ],
            'syncedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function tab(string $boardId, string $name, array $rows): array
    {
        return ['boardId' => $boardId, 'boardName' => $name, 'rows' => $rows, 'statusOptions' => [], 'syncedAt' => now()->toIso8601String()];
    }

    /**
     * @param  list<string>  $links
     * @return array<string, mixed>
     */
    private function demand(string $id, string $name, string $client, string $status, string $created, array $links = []): array
    {
        return ['Id' => $id, 'Url' => '', 'Nome' => $name, 'Grupo' => 'Backlog Forms', 'CriadoEm' => $created, 'Status' => $status, 'Tipo' => 'Feature', 'Cliente' => $client, 'Links' => $links];
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function rpc(string $tool, array $arguments = []): TestResponse
    {
        return BoardToolsTestServer::actingAs(User::factory()->withScreens(Screen::RawData)->create())->tool($tool, $arguments);
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function data(string $tool, array $arguments = []): array
    {
        $response = $this->rpc($tool, $arguments);
        $response->assertHasNoErrors();
        $text = (fn (): array => $this->content())->call($response)[0] ?? '';

        return json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    }
}

/**
 * Servidor de teste com as consultas dos quadros.
 */
class BoardToolsTestServer extends Server
{
    protected array $tools = [BoardsTool::class, BoardItemsTool::class, BoardSummaryTool::class, ClientReportTool::class];
}
