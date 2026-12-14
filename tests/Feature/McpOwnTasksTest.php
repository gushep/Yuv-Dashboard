<?php

namespace Tests\Feature;

use App\Mcp\Tools\ArchiveTaskTool;
use App\Mcp\Tools\CardDetailsTool;
use App\Mcp\Tools\CommentTaskTool;
use App\Mcp\Tools\CreateTaskTool;
use App\Mcp\Tools\GenerateTaskTool;
use App\Mcp\Tools\ListTasksTool;
use App\Mcp\Tools\MondayCardTool;
use App\Mcp\Tools\MoveTaskTool;
use App\Mcp\Tools\OpenImpedimentTool;
use App\Mcp\Tools\PublishScopeTool;
use App\Mcp\Tools\ResolveImpedimentTool;
use App\Mcp\Tools\TaskChecklistTool;
use App\Mcp\Tools\TaskOptionsTool;
use App\Mcp\Tools\UpdateTaskTool;
use App\Models\DailyAction;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskEvent;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Mcp\Server;
use Tests\TestCase;

/**
 * Ferramentas do MCP com METRICS_TASKS_SOURCE=metrics: leem e gravam nas tasks próprias, com a permissão do quadro pela
 * TaskPolicy e o histórico assinado pela pessoa do token, sem chamar o Monday.
 */
class McpOwnTasksTest extends TestCase
{
    use RefreshDatabase;

    private const OWN_ONLY_TOOLS = [ListTasksTool::class, MoveTaskTool::class, GenerateTaskTool::class, TaskChecklistTool::class];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-12 09:30', 'America/Sao_Paulo'));
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        Notification::fake();
        foreach (['Backlog', 'Em andamento', 'Ag. Validação'] as $position => $label) {
            TaskFieldOption::create(['field' => 'status', 'board' => TaskBoard::Tasks->value, 'label' => $label, 'position' => $position]);
        }
        foreach (['Planejada', 'Não Planejado'] as $position => $label) {
            TaskFieldOption::create(['field' => 'planned', 'label' => $label, 'position' => $position]);
        }
    }

    public function test_with_the_monday_source_the_own_task_tools_stay_hidden(): void
    {
        config(['metrics.tasks_source' => 'monday']);

        OwnTasksTestServer::actingAs($this->editor())->tools()->assertNotRegistered(self::OWN_ONLY_TOOLS);
        OwnTasksTestServer::actingAs($this->editor())->tool(ListTasksTool::class)->assertHasErrors();
    }

    public function test_tools_are_listed_by_the_board_permissions(): void
    {
        OwnTasksTestServer::actingAs($this->editor())->tools()->assertRegistered([...self::OWN_ONLY_TOOLS, CreateTaskTool::class, UpdateTaskTool::class, ArchiveTaskTool::class]);
        OwnTasksTestServer::actingAs($this->viewer())->tools()
            ->assertRegistered([ListTasksTool::class, CommentTaskTool::class, MoveTaskTool::class])
            ->assertNotRegistered([CreateTaskTool::class, UpdateTaskTool::class, ArchiveTaskTool::class, GenerateTaskTool::class]);
    }

    public function test_card_details_reads_the_task_by_code_or_monday_id_with_history_comments_and_checklist(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create(['name' => 'Exportar jornada', 'monday_item_id' => '901']);
        $task->comments()->create(['user_id' => $editor->id, 'body' => 'Validado em homologação.']);
        $task->checklistItems()->create(['body' => 'Revisar PR', 'position' => 1]);

        OwnTasksTestServer::actingAs($editor)->tool(CardDetailsTool::class, ['task_id' => $task->id, 'include_activity' => true])->assertOk()
            ->assertSee(['"taskId":'.$task->id, 'Exportar jornada', 'Validado em homologação.', 'Revisar PR', '"field":"created"', '/tarefas?item=901']);
        OwnTasksTestServer::actingAs($editor)->tool(CardDetailsTool::class, ['item' => '901'])->assertOk()->assertSee('"taskId":'.$task->id);
        OwnTasksTestServer::actingAs($editor)->tool(CardDetailsTool::class, ['item' => '555'])->assertHasErrors(['Task não encontrada no Metrics.']);
    }

    public function test_reading_a_task_of_a_hidden_board_is_refused(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $reader = User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view']])->create();

        OwnTasksTestServer::actingAs($reader)->tool(CardDetailsTool::class, ['task_id' => $task->id])
            ->assertHasErrors(['Sua conta não tem permissão para ver tasks no quadro Funil de Demandas do Metrics.']);
    }

    public function test_list_tasks_filters_and_hides_boards_the_person_cannot_see(): void
    {
        $sprint = Sprint::factory()->create(['number' => 20]);
        $listed = Task::factory()->create(['name' => 'Relatório de jornada']);
        $listed->sprints()->attach($sprint);
        Task::factory()->create(['name' => 'Outra sprint']);
        Task::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Demanda escondida']);
        $reader = User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view']])->create();

        OwnTasksTestServer::actingAs($reader)->tool(ListTasksTool::class, ['sprint' => 20])->assertOk()
            ->assertSee(['"total":1', '"taskId":'.$listed->id, 'Relatório de jornada'])->assertDontSee(['Outra sprint', 'Demanda escondida']);
        OwnTasksTestServer::actingAs($reader)->tool(ListTasksTool::class, ['board' => 'funil'])
            ->assertHasErrors(['Sua conta não tem permissão para ver tasks no quadro Funil de Demandas do Metrics.']);
    }

    public function test_task_options_bring_the_board_labels_people_and_open_sprints(): void
    {
        Sprint::factory()->create(['number' => 20, 'name' => 'Sprint 20']);

        OwnTasksTestServer::actingAs($this->editor())->tool(TaskOptionsTool::class, ['board' => 'tarefas'])->assertOk()
            ->assertSee(['"nome":"Tarefas"', '"options":["Backlog","Em andamento","Ag. Validação"]', '"name":"Carla Editora"', '"name":"Sprint 20"', 'data AAAA-MM-DD']);
    }

    public function test_create_task_creates_the_own_task_with_defaults_and_the_token_person_as_author(): void
    {
        $editor = $this->editor();
        $sprint = Sprint::factory()->create(['number' => 20]);

        OwnTasksTestServer::actingAs($editor)->tool(CreateTaskTool::class, ['name' => 'Exportar jornada em PDF', 'fields' => ['Prioridade' => 'Alta', 'estimate_hours' => 8]])
            ->assertOk()->assertSee(['"created":true', '"board":"tarefas"', '"defaults":["Status","Sprints","Planejada"]']);

        $task = Task::query()->sole();
        $this->assertSame(['Exportar jornada em PDF', 'Backlog', 'Não Planejado', 'Alta', 8.0, $editor->id], [$task->name, $task->status, $task->planned, $task->priority, (float) $task->estimate_hours, $task->created_by]);
        $this->assertSame([$sprint->id], $task->sprints()->pluck('sprints.id')->all());
        $this->assertSame($editor->id, $task->events()->where('field', 'created')->value('user_id'));
        $this->assertSame($editor->id, $task->events()->where('field', 'sprints')->value('user_id'));
        Http::assertNothingSent();
    }

    public function test_create_task_is_refused_on_a_board_without_create_permission_or_with_invalid_options(): void
    {
        $limited = User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['funil' => ['create']])->create();

        OwnTasksTestServer::actingAs($limited)->tool(CreateTaskTool::class, ['name' => 'Nova', 'board' => 'tarefas'])
            ->assertHasErrors(['Sua conta não tem permissão para criar tasks no quadro Tarefas do Metrics.']);
        OwnTasksTestServer::actingAs($this->editor())->tool(CreateTaskTool::class, ['name' => 'Nova', 'fields' => ['Status' => 'Pronto']])
            ->assertHasErrors(['O status "Pronto" não existe no quadro Tarefas.']);
        OwnTasksTestServer::actingAs($this->editor())->tool(CreateTaskTool::class, ['name' => 'Nova', 'fields' => ['Cor favorita' => 'azul']])
            ->assertHasErrors(['Campo não encontrado nas tasks do Metrics: Cor favorita.']);
        $this->assertSame(0, Task::query()->count());
    }

    public function test_update_task_changes_fields_by_title_and_records_the_history_with_the_actor(): void
    {
        $editor = $this->editor();
        $ana = User::factory()->create(['name' => 'Ana Souza']);
        $task = Task::factory()->create(['monday_item_id' => '901', 'estimate_hours' => 4]);

        OwnTasksTestServer::actingAs($editor)->tool(UpdateTaskTool::class, ['item_id' => '901', 'fields' => ['Status' => 'Em andamento', 'Responsáveis' => [$ana->id], 'Tempo estimado' => '']])
            ->assertOk()->assertSee(['"saved":true', '"taskId":'.$task->id, 'Status', 'Responsáveis']);

        $task->refresh();
        $this->assertSame(['Em andamento', null], [$task->status, $task->estimate_hours]);
        $this->assertSame([$ana->id], $task->assignees()->pluck('users.id')->all());
        $event = $task->events()->where('field', 'status')->sole();
        $this->assertSame(['Backlog', 'Em andamento', $editor->id, 'metrics'], [$event->from_value, $event->to_value, $event->user_id, $event->source]);
        $this->assertSame($editor->id, $task->events()->where('field', 'assignees')->value('user_id'));
    }

    public function test_update_task_without_edit_permission_changes_nothing(): void
    {
        $task = Task::factory()->create();

        OwnTasksTestServer::actingAs($this->viewer())->tool(UpdateTaskTool::class, ['task_id' => $task->id, 'fields' => ['Status' => 'Em andamento']])->assertHasErrors();
        OwnTasksTestServer::actingAs($this->limitedEditor())->tool(UpdateTaskTool::class, ['task_id' => $task->id, 'fields' => ['Status' => 'Em andamento']])
            ->assertHasErrors(['Sua conta não tem permissão para editar tasks no quadro Tarefas do Metrics.']);

        $this->assertSame('Backlog', $task->fresh()->status);
        $this->assertSame(0, TaskEvent::query()->where('field', 'status')->count());
    }

    public function test_comment_task_comments_as_the_token_person_and_respects_the_comment_permission(): void
    {
        $task = Task::factory()->create();
        $viewer = $this->viewer();

        OwnTasksTestServer::actingAs($viewer)->tool(CommentTaskTool::class, ['task_id' => $task->id, 'text' => 'Validado em homologação.'])
            ->assertOk()->assertSee(['"saved":true', '"commentId"']);
        $comment = TaskComment::query()->sole();
        $this->assertSame([$viewer->id, 'Validado em homologação.'], [$comment->user_id, $comment->body]);
        $this->assertSame($viewer->id, $task->events()->where('field', 'comment')->value('user_id'));

        $funnel = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        OwnTasksTestServer::actingAs($viewer)->tool(CommentTaskTool::class, ['task_id' => $funnel->id, 'text' => 'Sem permissão'])
            ->assertHasErrors(['Sua conta não tem permissão para comentar tasks no quadro Funil de Demandas do Metrics.']);
        $this->assertSame(1, TaskComment::query()->count());
    }

    public function test_archive_task_archives_with_history_and_needs_the_archive_permission(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create();

        OwnTasksTestServer::actingAs($this->limitedEditor())->tool(ArchiveTaskTool::class, ['task_id' => $task->id])
            ->assertHasErrors(['Sua conta não tem permissão para arquivar tasks no quadro Tarefas do Metrics.']);
        $this->assertNull($task->fresh()->archived_at);

        OwnTasksTestServer::actingAs($editor)->tool(ArchiveTaskTool::class, ['task_id' => $task->id])->assertOk()->assertSee('"archived":true');
        $this->assertNotNull($task->fresh()->archived_at);
        $this->assertSame($editor->id, $task->events()->where('field', 'archived_at')->value('user_id'));
    }

    public function test_move_task_needs_move_on_the_origin_and_create_on_the_target(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => null]);
        $viewer = $this->viewer();

        OwnTasksTestServer::actingAs($viewer)->tool(MoveTaskTool::class, ['task_id' => $task->id, 'board' => 'backlog'])
            ->assertHasErrors(['Sua conta não tem permissão para mover tasks no quadro Backlog do Metrics.']);
        $this->assertSame(TaskBoard::Funnel, $task->fresh()->board);

        $editor = $this->editor();
        OwnTasksTestServer::actingAs($editor)->tool(MoveTaskTool::class, ['task_id' => $task->id, 'board' => 'tarefas', 'status' => 'Pronto'])
            ->assertHasErrors(['O status "Pronto" não existe no quadro Tarefas.']);
        OwnTasksTestServer::actingAs($editor)->tool(MoveTaskTool::class, ['task_id' => $task->id, 'board' => 'tarefas', 'status' => 'Backlog'])
            ->assertOk()->assertSee(['"moved":true', '"board":"tarefas"']);
        $event = $task->events()->where('field', 'board')->sole();
        $this->assertSame(['funil', 'tarefas', $editor->id], [$event->from_value, $event->to_value, $event->user_id]);
    }

    public function test_generate_task_creates_the_linked_task_in_tarefas_only_from_demands(): void
    {
        $editor = $this->editor();
        $demand = Task::factory()->inBoard(TaskBoard::Backlog)->create(['name' => 'Exportar jornada', 'client' => 'ACME']);

        OwnTasksTestServer::actingAs($editor)->tool(GenerateTaskTool::class, ['task_id' => $demand->id, 'status' => 'Backlog'])
            ->assertOk()->assertSee(['"created":true', '"board":"tarefas"']);
        $generated = Task::query()->where('demand_id', $demand->id)->sole();
        $this->assertSame([TaskBoard::Tasks, 'Exportar jornada', 'ACME', $editor->id], [$generated->board, $generated->name, $generated->client, $generated->created_by]);
        $this->assertSame($editor->id, $generated->events()->where('field', 'created')->value('user_id'));

        OwnTasksTestServer::actingAs($editor)->tool(GenerateTaskTool::class, ['task_id' => $generated->id])
            ->assertHasErrors(['Só demandas do Funil ou do Backlog geram tasks em Tarefas.']);
    }

    public function test_task_checklist_adds_and_checks_items_with_the_actor_and_needs_edit_to_change(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create();

        OwnTasksTestServer::actingAs($editor)->tool(TaskChecklistTool::class, ['task_id' => $task->id, 'action' => 'add', 'text' => 'Revisar PR'])
            ->assertOk()->assertSee('Revisar PR');
        $item = $task->checklistItems()->sole();
        OwnTasksTestServer::actingAs($editor)->tool(TaskChecklistTool::class, ['task_id' => $task->id, 'action' => 'check', 'item_id' => $item->id])
            ->assertOk()->assertSee('"done":true');
        $this->assertSame($editor->id, $item->fresh()->done_by);
        $this->assertSame([$editor->id, $editor->id], $task->events()->where('field', 'checklist')->pluck('user_id')->all());

        OwnTasksTestServer::actingAs($this->viewer())->tool(TaskChecklistTool::class, ['task_id' => $task->id])->assertOk()->assertSee('Revisar PR');
        OwnTasksTestServer::actingAs($this->viewer())->tool(TaskChecklistTool::class, ['task_id' => $task->id, 'action' => 'remove', 'item_id' => $item->id])
            ->assertHasErrors(['Sua conta não tem permissão para editar tasks no quadro Tarefas do Metrics.']);
        $this->assertSame(1, $task->checklistItems()->count());
    }

    public function test_publish_scope_fills_the_description_moves_to_validation_and_fills_empty_estimate_and_responsible(): void
    {
        $editor = $this->editor();
        $ana = User::factory()->create(['name' => 'Ana Souza']);
        $task = Task::factory()->create(['estimate_hours' => null, 'description' => "Cliente pediu exportar.\nUrgente."]);

        OwnTasksTestServer::actingAs($editor)->tool(PublishScopeTool::class, ['task_id' => $task->id, 'scope' => "## Objetivo\nExportar.\n\n## Requisitos\n- RN01 exportar CSV", 'hours' => 12, 'responsible' => 'ana souza'])
            ->assertOk()->assertSee(['"acao":"preenchida"', 'alterado para Ag. Validação', 'preenchida (12h)', 'preenchido (Ana Souza)', '"completo":true']);

        $task->refresh();
        $this->assertSame(['Ag. Validação', 12.0, [$ana->id]], [$task->status, (float) $task->estimate_hours, $task->assignees()->pluck('users.id')->all()]);
        $this->assertStringStartsWith('<p><strong>Escopo Funcional V1</strong></p>', (string) $task->description);
        $this->assertStringContainsString('RN01 exportar CSV', (string) $task->description);
        $this->assertStringEndsWith('<h2>📝 Descrição original</h2>Cliente pediu exportar.<br>Urgente.', (string) $task->description);
        $this->assertSame(0, TaskComment::query()->count());
        $this->assertSame($editor->id, $task->events()->where('field', 'status')->value('user_id'));

        OwnTasksTestServer::actingAs($editor)->tool(PublishScopeTool::class, ['task_id' => $task->id, 'scope' => 'Outro'])
            ->assertHasErrors(['A task já tem um Escopo Funcional V1. Para corrigir, revise com o usuário e informe replace_existing=true.']);
        OwnTasksTestServer::actingAs($editor)->tool(PublishScopeTool::class, ['task_id' => $task->id, 'scope' => 'Corrigido', 'replace_existing' => true])
            ->assertOk()->assertSee('"acao":"substituida"');

        $description = (string) $task->refresh()->description;
        $this->assertStringContainsString('Corrigido', $description);
        $this->assertStringNotContainsString('RN01', $description);
        $this->assertSame(1, substr_count($description, 'Descrição original'));
        $this->assertSame(0, TaskComment::query()->count());
    }

    public function test_publish_scope_does_not_duplicate_a_scope_already_published_as_a_comment(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create();
        $task->comments()->create(['user_id' => $editor->id, 'body' => "Escopo Funcional V1\n\nAntigo"]);

        OwnTasksTestServer::actingAs($editor)->tool(PublishScopeTool::class, ['task_id' => $task->id, 'scope' => 'Novo'])
            ->assertHasErrors(['A task já tem um Escopo Funcional V1. Para corrigir, revise com o usuário e informe replace_existing=true.']);
        $this->assertNull($task->refresh()->description);
    }

    public function test_monday_card_reads_the_task_with_the_demand_chain(): void
    {
        $funnel = Task::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Demanda do cliente']);
        $backlog = Task::factory()->inBoard(TaskBoard::Backlog)->create(['name' => 'Preparar exportação', 'demand_id' => $funnel->id]);

        OwnTasksTestServer::actingAs($this->editor())->tool(MondayCardTool::class, ['task_id' => $backlog->id])->assertOk()
            ->assertSee(['"quadro":"backlog"', 'Preparar exportação', 'Demanda do cliente', '"taskId":'.$funnel->id]);
    }

    public function test_impediment_links_an_own_task_and_comments_the_notice_and_the_resolution_on_it(): void
    {
        $editor = User::factory()->withScreens(Screen::RawData, Screen::DailyScrum)->canUpdateItems()->create(['name' => 'Carla Editora']);
        Sprint::factory()->create(['number' => 20]);
        $task = Task::factory()->create(['name' => 'Relatório de jornada']);

        OwnTasksTestServer::actingAs($editor)->tool(OpenImpedimentTool::class, ['description' => 'Sem acesso ao ambiente', 'task_id' => $task->id])
            ->assertOk()->assertSee(['"opened":true', '"sprint":20', '"taskId":'.$task->id]);
        $action = DailyAction::query()->sole();
        $this->assertSame([(string) $task->id, DailyAction::PUBLISHED], [$action->item_id, $action->notice_status]);

        OwnTasksTestServer::actingAs($editor)->tool(ResolveImpedimentTool::class, ['action_id' => $action->id, 'resolution' => 'Acesso liberado pela Infra.'])
            ->assertOk()->assertSee(['"resolved":true', '"status":"done"']);

        $bodies = TaskComment::query()->where('task_id', $task->id)->orderBy('id')->pluck('body')->all();
        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('NOVA PENDÊNCIA', $bodies[0]);
        $this->assertStringContainsString('Acesso liberado pela Infra.', $bodies[1]);
        $this->assertSame([$editor->id, $editor->id], $task->events()->where('field', 'comment')->pluck('user_id')->all());
        Http::assertNothingSent();
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create(['name' => 'Carla Editora']);
    }

    /** Vê os quadros e comenta só em Tarefas; move no Funil, mas não cria em nenhum quadro. */
    private function viewer(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['funil' => ['view', 'move'], 'backlog' => ['view'], 'tarefas' => ['view', 'comment']])->create();
    }

    /** Edita e arquiva só no Funil; em Tarefas cria e move, mas não edita nem arquiva. */
    private function limitedEditor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['funil' => ['edit', 'archive'], 'tarefas' => ['view', 'create', 'move']])->create();
    }
}

class OwnTasksTestServer extends Server
{
    protected array $tools = [
        TaskOptionsTool::class, CreateTaskTool::class, UpdateTaskTool::class, CommentTaskTool::class, ArchiveTaskTool::class,
        ListTasksTool::class, MoveTaskTool::class, GenerateTaskTool::class, TaskChecklistTool::class,
        CardDetailsTool::class, MondayCardTool::class, PublishScopeTool::class, OpenImpedimentTool::class, ResolveImpedimentTool::class,
    ];
}
