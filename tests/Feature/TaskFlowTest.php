<?php

namespace Tests\Feature;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TaskFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_approving_moves_the_demand_itself_to_the_backlog_stage_without_a_copy(): void
    {
        $this->statuses(TaskBoard::Funnel, ['Novo', 'Aprovado', 'Recusado']);
        $this->statuses(TaskBoard::Backlog, ['Falta escopo', 'Em análise']);
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo', 'client' => 'ARQIA']);
        $user = $this->user(['funil' => ['view', 'move'], 'backlog' => ['move', 'create']]);

        $this->actingAs($user)->postJson("/api/tasks/{$demand->id}/approve")->assertOk()
            ->assertJsonPath('task.id', $demand->id)->assertJsonPath('task.board', 'backlog')
            ->assertJsonPath('task.status', 'Falta escopo')->assertJsonPath('task.client', 'ARQIA')
            ->assertJsonMissingPath('created');

        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'flow', 'to_value' => json_encode('approved'), 'user_id' => $user->id]);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'board', 'from_value' => json_encode('funil'), 'to_value' => json_encode('backlog')]);
        $this->postJson("/api/tasks/{$demand->id}/approve")->assertUnprocessable();
    }

    public function test_approving_uses_the_backlog_label_when_the_backlog_has_no_status_options(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);

        $this->actingAs($this->user(['funil' => ['move'], 'backlog' => ['create']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertOk()->assertJsonPath('task.status', 'Backlog');
    }

    public function test_priority_follows_to_the_target_label_that_differs_only_by_accent_or_case_when_approving_and_planning(): void
    {
        foreach (['Média', 'Crítico', 'Alta'] as $label) {
            TaskFieldOption::factory()->create(['field' => 'priority', 'board' => null, 'label' => $label]);
        }
        $critical = Task::factory()->inBoard(TaskBoard::Funnel)->create(['priority' => 'Critico']);
        $medium = Task::factory()->inBoard(TaskBoard::Funnel)->create(['priority' => 'media']);
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['funil' => ['view', 'move'], 'backlog' => ['view', 'move', 'create'], 'tarefas' => ['create']]));

        $this->postJson("/api/tasks/{$critical->id}/approve")->assertOk()->assertJsonPath('task.priority', 'Crítico');
        $this->postJson("/api/tasks/{$medium->id}/approve")->assertOk()->assertJsonPath('task.priority', 'Média');
        $this->postJson("/api/tasks/{$medium->id}/plan", ['sprint_id' => $sprint->id])->assertOk()->assertJsonPath('task.priority', 'Média');
    }

    public function test_decisions_are_taken_once_per_stage_and_the_buttons_follow_the_stage(): void
    {
        Notification::fake();
        $approved = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $rejected = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['funil' => ['view', 'move', 'edit', 'comment'], 'backlog' => ['view', 'move', 'edit', 'comment', 'create'], 'tarefas' => ['view', 'move', 'create']]));

        $this->getJson("/api/tasks/{$rejected->id}")->assertJsonPath('task.can.approve', true)->assertJsonPath('task.can.reject', true);
        $this->getJson("/api/tasks/{$item->id}")->assertJsonPath('task.can.plan', true);
        $this->postJson("/api/tasks/{$approved->id}/approve")->assertOk();
        $this->postJson("/api/tasks/{$rejected->id}/reject", ['reason' => 'Fora do escopo'])->assertOk();
        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertOk();

        $this->postJson("/api/tasks/{$approved->id}/reject", ['reason' => 'Mudei de ideia'])->assertUnprocessable();
        $this->postJson("/api/tasks/{$rejected->id}/approve")->assertUnprocessable()->assertJsonPath('errors.task.0', 'Esta demanda já foi recusada.');
        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertUnprocessable();
        $this->assertDatabaseCount('tasks', 3);

        $listed = collect($this->getJson('/api/tasks?per_page=200')->json('tasks'))->keyBy('id');
        $this->assertSame([false, false, true], [$listed[$approved->id]['can']['approve'], $listed[$approved->id]['can']['reject'], $listed[$approved->id]['can']['plan']]);
        $this->assertSame([false, false], [$listed[$rejected->id]['can']['approve'], $listed[$rejected->id]['can']['reject']]);
        $this->assertFalse($listed[$item->id]['can']['plan']);
        $this->getJson("/api/tasks/{$rejected->id}")->assertJsonPath('task.can.approve', false)->assertJsonPath('task.can.reject', false);
        $this->getJson("/api/tasks/{$item->id}")->assertJsonPath('task.can.plan', false);
    }

    public function test_approving_and_planning_require_editing_or_reordering_the_demand_and_creating_in_the_target(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $sprint = Sprint::factory()->create();

        $this->actingAs($this->user(['funil' => ['view', 'move'], 'backlog' => ['view']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertForbidden();
        $this->actingAs($this->user(['funil' => ['view'], 'backlog' => ['view', 'create']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertForbidden();
        $this->actingAs($this->user(['backlog' => ['view', 'comment'], 'tarefas' => ['create']]))
            ->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertForbidden();
        $this->assertSame([TaskBoard::Funnel, TaskBoard::Backlog], [$demand->fresh()->board, $item->fresh()->board]);

        $this->actingAs($this->user(['funil' => ['view', 'edit'], 'backlog' => ['create']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertOk()->assertJsonPath('task.board', 'backlog');
        $this->actingAs($this->user(['backlog' => ['view', 'edit'], 'tarefas' => ['create']]))
            ->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertOk()->assertJsonPath('task.board', 'tarefas');
    }

    public function test_only_funnel_demands_can_be_approved_or_rejected(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $this->actingAs($this->user(['backlog' => ['view', 'move', 'edit', 'comment', 'create']]));

        $this->postJson("/api/tasks/{$item->id}/approve")->assertUnprocessable()->assertJsonValidationErrors('task');
        $this->postJson("/api/tasks/{$item->id}/reject", ['reason' => 'Fora do escopo'])->assertUnprocessable();
    }

    public function test_rejecting_sets_the_rejected_status_and_posts_the_reason_as_a_comment(): void
    {
        Notification::fake();
        $this->statuses(TaskBoard::Funnel, ['Novo', 'Aprovado', 'Recusado']);
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $user = $this->user(['funil' => ['view', 'edit', 'comment']]);
        $this->actingAs($user);

        $this->postJson("/api/tasks/{$demand->id}/reject")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/tasks/{$demand->id}/reject", ['reason' => 'Já existe no produto.'])->assertOk()
            ->assertJsonPath('task.status', 'Recusado')->assertJsonPath('task.board', 'funil');

        $this->assertDatabaseHas('task_comments', ['task_id' => $demand->id, 'user_id' => $user->id, 'body' => 'Demanda recusada. Motivo: Já existe no produto.']);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'flow', 'to_value' => json_encode('rejected')]);
    }

    public function test_rejecting_uses_the_label_of_the_funnel_imported_from_monday(): void
    {
        Notification::fake();
        $this->statuses(TaskBoard::Funnel, ['Validado', 'Novo', 'Aguardando Validação', 'Descontinuado', 'Adicionado no backlog']);
        $rejected = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);

        $this->actingAs($this->user(['funil' => ['view', 'edit', 'comment']]))
            ->postJson("/api/tasks/{$rejected->id}/reject", ['reason' => 'Fora do escopo'])->assertOk()->assertJsonPath('task.status', 'Descontinuado');
    }

    public function test_rejecting_requires_editing_and_commenting_on_the_demand(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);

        $this->actingAs($this->user(['funil' => ['view', 'comment']]))
            ->postJson("/api/tasks/{$demand->id}/reject", ['reason' => 'Não'])->assertForbidden();

        $this->assertSame('Novo', $demand->fresh()->status);
        $this->assertDatabaseCount('task_comments', 0);
    }

    public function test_planning_moves_the_task_itself_to_the_execution_stage_in_the_sprint(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create(['name' => 'Filtro por modelo']);
        $sprint = Sprint::factory()->create(['name' => 'Sprint 40']);
        $user = $this->user(['backlog' => ['view', 'move'], 'tarefas' => ['view', 'create']]);

        $this->actingAs($user)->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertOk()
            ->assertJsonPath('task.id', $item->id)->assertJsonPath('task.board', 'tarefas')
            ->assertJsonPath('task.name', 'Filtro por modelo')->assertJsonPath('task.sprints.0.id', $sprint->id)
            ->assertJsonPath('task.status', 'Backlog')->assertJsonMissingPath('created');

        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseHas('sprint_task', ['task_id' => $item->id, 'sprint_id' => $sprint->id]);
        $this->assertDatabaseHas('task_events', ['task_id' => $item->id, 'field' => 'board', 'from_value' => json_encode('backlog'), 'to_value' => json_encode('tarefas')]);
        $flow = collect($this->getJson("/api/tasks/{$item->id}/events")->json('events'))->firstWhere('field', 'flow');
        $this->assertSame('Planejada na Sprint 40', $flow['toText']);
    }

    public function test_planning_always_marks_the_task_as_planned_even_when_the_backlog_item_says_otherwise(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create(['planned' => 'Não Planejado']);
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['backlog' => ['view', 'move'], 'tarefas' => ['create']]));

        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertOk()
            ->assertJsonPath('task.planned', 'Planejada');
    }

    public function test_planning_without_status_uses_the_backlog_label_of_the_tasks_board(): void
    {
        $this->statuses(TaskBoard::Tasks, ['Em andamento', 'BACKLÓG', 'Concluído']);
        $first = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $second = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['backlog' => ['view', 'move'], 'tarefas' => ['create']]));

        $this->postJson("/api/tasks/{$first->id}/plan", ['sprint_id' => $sprint->id])->assertOk()
            ->assertJsonPath('task.status', 'BACKLÓG');
        $this->postJson("/api/tasks/{$second->id}/plan", ['sprint_id' => $sprint->id, 'status' => 'Em andamento'])->assertOk()
            ->assertJsonPath('task.status', 'Em andamento');
    }

    public function test_planning_refuses_completed_sprints_items_outside_the_backlog_and_users_without_create_in_tasks(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $done = Sprint::factory()->create(['completed_at' => now()]);
        $open = Sprint::factory()->create();
        $user = $this->user(['funil' => ['move'], 'backlog' => ['move'], 'tarefas' => ['view']]);
        $this->actingAs($user);

        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $open->id])->assertForbidden();

        $user->update(['task_permissions' => ['view', 'move', 'create']]);
        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $done->id])->assertUnprocessable()->assertJsonValidationErrors('sprint_id');
        $this->postJson("/api/tasks/{$item->id}/plan")->assertUnprocessable()->assertJsonValidationErrors('sprint_id');
        $this->postJson("/api/tasks/{$demand->id}/plan", ['sprint_id' => $open->id])->assertUnprocessable();
        $this->assertSame(0, Task::query()->where('board', 'tarefas')->count());
    }

    public function test_generating_moves_the_demand_itself_to_the_execution_stage_without_a_sprint(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Exportar jornada']);
        $this->actingAs($this->user(['funil' => ['view'], 'tarefas' => ['view', 'create']]));

        $this->postJson("/api/tasks/{$demand->id}/generate")->assertOk()
            ->assertJsonPath('task.id', $demand->id)->assertJsonPath('task.board', 'tarefas')
            ->assertJsonPath('task.status', 'Backlog')->assertJsonPath('task.sprints', []);

        $this->assertDatabaseCount('tasks', 1);
        $this->postJson("/api/tasks/{$demand->id}/generate")->assertUnprocessable()->assertJsonValidationErrors('task');
    }

    /**
     * Pessoa com o conjunto único de permissões: a soma das ações listadas por etapa.
     *
     * @param  array<string, list<string>>  $permissions
     */
    private function user(array $permissions): User
    {
        $actions = array_values(array_unique(array_merge(...array_values($permissions))));

        return User::factory()->withScreens(Screen::RawData)->withTaskPermissions($actions)->create();
    }

    /**
     * Cadastra os status no catálogo global, depois dos que já existem. A etapa só documenta de onde o rótulo vinha.
     *
     * @param  list<string>  $labels
     */
    private function statuses(TaskBoard $board, array $labels): void
    {
        $start = TaskFieldOption::query()->where('field', 'status')->count();
        foreach ($labels as $offset => $label) {
            TaskFieldOption::factory()->create(['board' => null, 'label' => $label, 'position' => $start + $offset]);
        }
    }
}
