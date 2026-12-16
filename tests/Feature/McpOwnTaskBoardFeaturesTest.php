<?php

namespace Tests\Feature;

use App\Mcp\Tools\BoardAutomationsTool;
use App\Mcp\Tools\CardDetailsTool;
use App\Mcp\Tools\CreateTaskTool;
use App\Mcp\Tools\MondayCardTool;
use App\Mcp\Tools\TaskOptionsTool;
use App\Mcp\Tools\TaskTimeTool;
use App\Mcp\Tools\UpdateTaskTool;
use App\Models\BoardAutomation;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskAutomationRun;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\Services\BoardColumns;
use App\TaskBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Mcp\Server;
use Tests\TestCase;

/**
 * Recursos da Fase 7 nas ferramentas do MCP com as tasks próprias (METRICS_TASKS_SOURCE=metrics): colunas
 * personalizadas, rastreamento de tempo e automações, com a permissão do quadro pela TaskPolicy.
 */
class McpOwnTaskBoardFeaturesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-12 09:30', 'America/Sao_Paulo'));
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        Notification::fake();
        foreach (['Backlog', 'Em andamento'] as $position => $label) {
            TaskFieldOption::create(['field' => 'status', 'board' => TaskBoard::Tasks->value, 'label' => $label, 'position' => $position]);
        }
    }

    public function test_task_options_list_the_fixed_and_custom_columns_of_the_board(): void
    {
        $this->customColumn();

        OwnTaskBoardTestServer::actingAs($this->editor())->tool(TaskOptionsTool::class, ['board' => 'tarefas'])->assertOk()
            ->assertSee(['"colunas":', '"key":"custom:ambiente"', '"label":"Ambiente"', '"campo":"custom:ambiente"', '"options":["Homologação","Produção"]', '"fixa":false', '"key":"status"', '"campo":"status"']);
    }

    public function test_create_and_update_task_fill_custom_columns_with_history_and_validation(): void
    {
        $this->customColumn();
        $editor = $this->editor();

        OwnTaskBoardTestServer::actingAs($editor)->tool(CreateTaskTool::class, ['name' => 'Exportar', 'fields' => ['custom:ambiente' => 'Produção']])->assertOk();
        $task = Task::query()->sole();
        $this->assertSame(['ambiente' => 'Produção'], app(BoardColumns::class)->valuesOf($task));

        OwnTaskBoardTestServer::actingAs($editor)->tool(UpdateTaskTool::class, ['task_id' => $task->id, 'fields' => ['custom:ambiente' => 'Homologação']])
            ->assertOk()->assertSee(['"saved":true', 'Ambiente']);
        $this->assertSame(['ambiente' => 'Homologação'], app(BoardColumns::class)->valuesOf($task->fresh()));
        $event = $task->events()->where('field', 'custom:ambiente')->reorder()->latest('id')->first();
        $this->assertSame(['Produção', 'Homologação', $editor->id], [$event->from_value, $event->to_value, $event->user_id]);

        OwnTaskBoardTestServer::actingAs($editor)->tool(UpdateTaskTool::class, ['task_id' => $task->id, 'fields' => ['custom:ambiente' => 'Staging']])
            ->assertHasErrors(['Ambiente: a opção "Staging" não existe nesta coluna.']);
        OwnTaskBoardTestServer::actingAs($editor)->tool(UpdateTaskTool::class, ['task_id' => $task->id, 'fields' => ['custom:inexistente' => 'x']])
            ->assertHasErrors(['A coluna "inexistente" não existe.']);
        $this->assertSame(['ambiente' => 'Homologação'], app(BoardColumns::class)->valuesOf($task->fresh()));
    }

    public function test_card_details_and_monday_card_show_the_custom_values(): void
    {
        $this->customColumn();
        $task = Task::factory()->create(['name' => 'Exportar']);
        app(BoardColumns::class)->apply($task, ['ambiente' => 'Produção']);

        OwnTaskBoardTestServer::actingAs($this->editor())->tool(CardDetailsTool::class, ['task_id' => $task->id])->assertOk()
            ->assertSee(['"colunasPersonalizadas":[{"key":"custom:ambiente","label":"Ambiente","type":"status","value":"Produção"}]']);
        OwnTaskBoardTestServer::actingAs($this->editor())->tool(MondayCardTool::class, ['task_id' => $task->id])->assertOk()
            ->assertSee('"label":"Ambiente"');
    }

    public function test_task_time_starts_stops_and_adds_manual_time_summing_the_real_hours(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create(['real_hours' => 1]);
        $other = Task::factory()->create();

        OwnTaskBoardTestServer::actingAs($editor)->tool(TaskTimeTool::class, ['task_id' => $other->id, 'action' => 'start'])->assertOk();
        OwnTaskBoardTestServer::actingAs($editor)->tool(TaskTimeTool::class, ['task_id' => $task->id, 'action' => 'start'])->assertOk()
            ->assertSee(['"acao":"start"', '"runningSince":"', '"cronometrosParados":[{"taskId":'.$other->id]);
        $this->travel(30)->minutes();
        OwnTaskBoardTestServer::actingAs($editor)->tool(TaskTimeTool::class, ['task_id' => $task->id, 'action' => 'stop'])->assertOk()
            ->assertSee(['"realHours":1.5', '"totalSeconds":1800', '"runningSince":null']);
        OwnTaskBoardTestServer::actingAs($editor)->tool(TaskTimeTool::class, ['task_id' => $task->id, 'action' => 'stop'])
            ->assertHasErrors(['Você não tem cronômetro rodando nesta task.']);
        OwnTaskBoardTestServer::actingAs($editor)->tool(TaskTimeTool::class, ['task_id' => $task->id, 'action' => 'add', 'minutes' => 90, 'date' => '2026-11-11', 'note' => 'Pareamento'])
            ->assertOk()->assertSee(['"realHours":3', '"totalSeconds":7200', 'Pareamento']);
        $this->assertSame($editor->id, $task->events()->where('field', 'real_hours')->reorder()->latest('id')->value('user_id'));

        OwnTaskBoardTestServer::actingAs($editor)->tool(CardDetailsTool::class, ['task_id' => $task->id])->assertOk()
            ->assertSee(['"rastreamentoDeTempo":{"totalSeconds":7200,"totalHours":2']);
    }

    public function test_task_time_reads_with_view_and_needs_edit_to_record(): void
    {
        $task = Task::factory()->create();
        $viewer = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create();

        OwnTaskBoardTestServer::actingAs($viewer)->tool(TaskTimeTool::class, ['task_id' => $task->id])->assertOk()->assertSee('"totalSeconds":0');
        OwnTaskBoardTestServer::actingAs($viewer)->tool(TaskTimeTool::class, ['task_id' => $task->id, 'action' => 'add', 'minutes' => 30, 'date' => '2026-11-12'])
            ->assertHasErrors(['Sua conta não tem permissão para editar tasks do Metrics.']);
        $this->assertSame(0, $task->timeEntries()->count());
    }

    public function test_board_automations_lists_every_rule_with_recent_runs_and_the_creation_stage(): void
    {
        $task = Task::factory()->create(['name' => 'Exportar']);
        $automation = BoardAutomation::factory()->create(['name' => 'Prioriza QA', 'runs_count' => 2]);
        $automation->runs()->create(['task_id' => $task->id, 'status' => TaskAutomationRun::ERROR, 'message' => 'Opção inexistente', 'ran_at' => now()]);
        $demand = BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Demanda nova chega', 'trigger' => ['type' => 'task_created']]);
        $reader = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create();

        OwnTaskBoardTestServer::actingAs($reader)->tool(BoardAutomationsTool::class)->assertOk()
            ->assertSee(['"total":'.BoardAutomation::query()->count(), 'Prioriza QA', '"status_changed"', '"status":"erro"', 'Opção inexistente', '"taskId":'.$task->id, 'Demanda nova chega'])
            ->assertDontSee('"quadro"');
        OwnTaskBoardTestServer::actingAs($reader)->tool(BoardAutomationsTool::class, ['automation_id' => $demand->id])->assertOk()
            ->assertSee(['"total":1', '"type":"task_created","stage":"funil"']);
    }

    public function test_with_the_monday_source_the_new_tools_stay_hidden(): void
    {
        config(['metrics.tasks_source' => 'monday']);

        OwnTaskBoardTestServer::actingAs($this->editor())->tools()->assertNotRegistered([TaskTimeTool::class, BoardAutomationsTool::class]);
    }

    private function customColumn(): BoardColumn
    {
        return app(BoardColumns::class)->create(['label' => 'Ambiente', 'type' => 'status', 'options' => [['label' => 'Homologação'], ['label' => 'Produção']]]);
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create(['name' => 'Carla Editora']);
    }
}

class OwnTaskBoardTestServer extends Server
{
    protected array $tools = [
        TaskOptionsTool::class, CreateTaskTool::class, UpdateTaskTool::class, CardDetailsTool::class, MondayCardTool::class,
        TaskTimeTool::class, BoardAutomationsTool::class,
    ];
}
