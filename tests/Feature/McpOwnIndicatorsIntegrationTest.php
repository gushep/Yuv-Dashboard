<?php

namespace Tests\Feature;

use App\Mcp\Tools\BurndownTool;
use App\Mcp\Tools\ControlTowerTool;
use App\Mcp\Tools\DashboardTool;
use App\Mcp\Tools\ForecastTool;
use App\Mcp\Tools\ReleaseTool;
use App\Mcp\Tools\SprintMetricsTool;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Screen;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\TestCase;

/** Ferramentas reais, snapshots reais e banco em memória: nenhuma simulação da camada de indicadores. */
class McpOwnIndicatorsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_sprint_and_forecast_read_the_local_database_without_a_monday_connection(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'America/Sao_Paulo'));
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $owner = User::factory()->create(['name' => 'Ana']);
        $task = Task::factory()->create(['name' => 'Rever acesso', 'status' => 'Em andamento', 'estimate_hours' => 8, 'real_hours' => 6, 'remaining_hours' => 5]);
        $task->syncSprints([$sprint->id]);
        $task->syncAssignees([$owner->id]);
        $viewer = User::factory()->withScreens(Screen::Dashboard, Screen::Sprints, Screen::Forecast)->create();

        $dashboard = $this->data(OwnIndicatorsIntegrationServer::actingAs($viewer)->tool(DashboardTool::class));
        $metrics = $this->data(OwnIndicatorsIntegrationServer::actingAs($viewer)->tool(SprintMetricsTool::class, ['sprint' => 42]));
        $forecast = $this->data(OwnIndicatorsIntegrationServer::actingAs($viewer)->tool(ForecastTool::class, ['sprint' => 42]));

        $this->assertSame(1, $dashboard['total']['tot']);
        $this->assertSame(0, $dashboard['total']['done']);
        $this->assertSame(42, $metrics['sprint']);
        $this->assertStringContainsString('Rever acesso', json_encode($metrics, JSON_UNESCAPED_UNICODE));
        $this->assertSame(300, $forecast['developers'][0]['known']);
        $this->assertSame('Ana', $forecast['developers'][0]['name']);
        $this->assertEmpty(MondayConnection::current()->token);
        Http::assertNothingSent();
    }

    public function test_tower_burndown_and_release_read_local_history_and_comments_without_monday(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00:00', 'America/Sao_Paulo'));
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $task = Task::factory()->create(['name' => 'Publicar mapa', 'status' => 'Backlog', 'description' => '<p>Entrega do mapa revisado.</p>']);
        $task->syncSprints([$sprint->id]);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'America/Sao_Paulo'));
        $task->update(['status' => 'Implementado']);
        $viewer = User::factory()->withScreens(Screen::ControlTower, Screen::Burndown, Screen::Release)->create();

        $tower = $this->data(OwnIndicatorsIntegrationServer::actingAs($viewer)->tool(ControlTowerTool::class, ['sprint' => 42]));
        $burndown = $this->data(OwnIndicatorsIntegrationServer::actingAs($viewer)->tool(BurndownTool::class, ['sprint' => 42]));
        $release = $this->data(OwnIndicatorsIntegrationServer::actingAs($viewer)->tool(ReleaseTool::class, ['sprint' => 42]));

        $this->assertTrue($tower['available']);
        $this->assertSame(1, $tower['totals']['done']);
        $this->assertTrue($burndown['available']);
        $this->assertSame(0, $burndown['panels'][0]['points'][0]['done']);
        $this->assertSame(1, $burndown['panels'][0]['points'][1]['done']);
        $this->assertSame(1, $release['total']);
        $this->assertSame('Publicar mapa', $release['groups'][0]['items'][0]['title']);
        $this->assertSame('/tarefas?task='.$task->id, $release['groups'][0]['items'][0]['url']);
        Http::assertNothingSent();
    }

    /** @return array<string, mixed> */
    private function data(TestResponse $response): array
    {
        $response->assertHasNoErrors();
        $text = (fn (): array => $this->content())->call($response)[0];

        return json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    }
}

class OwnIndicatorsIntegrationServer extends Server
{
    protected array $tools = [DashboardTool::class, SprintMetricsTool::class, ForecastTool::class, ControlTowerTool::class, BurndownTool::class, ReleaseTool::class];
}
