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

    public function test_approving_creates_the_backlog_item_linked_to_the_demand_and_marks_it_approved(): void
    {
        $this->statuses(TaskBoard::Funnel, ['Novo', 'Aprovado', 'Recusado']);
        $this->statuses(TaskBoard::Backlog, ['Pendente', 'Em análise']);
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo', 'client' => 'ARQIA']);
        $user = $this->user(['funil' => ['view', 'move'], 'backlog' => ['create']]);

        $response = $this->actingAs($user)->postJson("/api/tasks/{$demand->id}/approve")->assertCreated()
            ->assertJsonPath('task.status', 'Aprovado')
            ->assertJsonPath('created.board', 'backlog')->assertJsonPath('created.status', 'Pendente')
            ->assertJsonPath('created.demandId', $demand->id)->assertJsonPath('created.client', 'ARQIA');

        $this->assertDatabaseHas('tasks', ['id' => $response->json('created.id'), 'created_by' => $user->id]);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'flow', 'to_value' => json_encode('approved')]);
        $this->postJson("/api/tasks/{$demand->id}/approve")->assertUnprocessable();
        $this->assertSame(1, Task::query()->where('board', 'backlog')->count());
    }

    public function test_priority_follows_to_the_target_label_that_differs_only_by_accent_or_case_when_approving_and_planning(): void
    {
        foreach ([TaskBoard::Backlog->value => ['Média', 'Crítico'], TaskBoard::Tasks->value => ['MÉDIA', 'Alta']] as $board => $labels) {
            foreach ($labels as $label) {
                TaskFieldOption::factory()->create(['field' => 'priority', 'board' => $board, 'label' => $label]);
            }
        }
        $critical = Task::factory()->inBoard(TaskBoard::Funnel)->create(['priority' => 'Critico']);
        $medium = Task::factory()->inBoard(TaskBoard::Funnel)->create(['priority' => 'media']);
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['funil' => ['view', 'move'], 'backlog' => ['view', 'move', 'create'], 'tarefas' => ['create']]));

        $this->postJson("/api/tasks/{$critical->id}/approve")->assertCreated()->assertJsonPath('created.priority', 'Crítico');
        $backlogItem = $this->postJson("/api/tasks/{$medium->id}/approve")->assertCreated()->assertJsonPath('created.priority', 'Média')->json('created.id');
        $this->postJson("/api/tasks/{$backlogItem}/plan", ['sprint_id' => $sprint->id])->assertCreated()->assertJsonPath('created.priority', 'MÉDIA');
    }

    public function test_decided_demands_and_planned_items_refuse_a_second_decision_and_hide_the_buttons(): void
    {
        Notification::fake();
        $approved = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $rejected = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['funil' => ['view', 'move', 'edit', 'comment'], 'backlog' => ['view', 'move', 'create'], 'tarefas' => ['create']]));

        $this->getJson("/api/tasks/{$rejected->id}")->assertJsonPath('task.can.approve', true)->assertJsonPath('task.can.reject', true);
        $this->getJson("/api/tasks/{$item->id}")->assertJsonPath('task.can.plan', true);
        $this->postJson("/api/tasks/{$approved->id}/approve")->assertCreated();
        $this->postJson("/api/tasks/{$rejected->id}/reject", ['reason' => 'Fora do escopo'])->assertOk();
        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertCreated();

        $this->postJson("/api/tasks/{$approved->id}/reject", ['reason' => 'Mudei de ideia'])->assertUnprocessable()->assertJsonPath('errors.task.0', 'Esta demanda já foi aprovada.');
        $this->postJson("/api/tasks/{$rejected->id}/approve")->assertUnprocessable()->assertJsonPath('errors.task.0', 'Esta demanda já foi recusada.');
        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertUnprocessable()->assertJsonPath('errors.task.0', 'Este item já foi planejado em uma sprint.');
        $this->assertSame(1, Task::query()->where('board', 'tarefas')->count());

        $listed = collect($this->getJson('/api/tasks?per_page=200')->json('tasks'))->keyBy('id');
        foreach ([$approved, $rejected] as $demand) {
            $this->assertSame([false, false], [$listed[$demand->id]['can']['approve'], $listed[$demand->id]['can']['reject']]);
            $this->getJson("/api/tasks/{$demand->id}")->assertJsonPath('task.can.approve', false)->assertJsonPath('task.can.reject', false);
        }
        $this->assertFalse($listed[$item->id]['can']['plan']);
        $this->getJson("/api/tasks/{$item->id}")->assertJsonPath('task.can.plan', false);
    }

    public function test_approving_keeps_the_status_when_the_funnel_has_no_approved_label_but_records_the_step(): void
    {
        $this->statuses(TaskBoard::Funnel, ['Novo', 'Em triagem']);
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Em triagem']);

        $this->actingAs($this->user(['funil' => ['move'], 'backlog' => ['create']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertCreated()->assertJsonPath('created.status', 'Backlog');

        $this->assertSame('Em triagem', $demand->fresh()->status);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'flow']);
    }

    public function test_approving_and_rejecting_use_the_labels_of_the_funnel_imported_from_monday(): void
    {
        Notification::fake();
        $this->statuses(TaskBoard::Funnel, ['Validado', 'Novo', 'Aguardando Validação', 'Descontinuado', 'Adicionado no backlog']);
        $approved = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $rejected = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $this->actingAs($this->user(['funil' => ['view', 'move', 'edit', 'comment'], 'backlog' => ['create']]));

        $this->postJson("/api/tasks/{$approved->id}/approve")->assertCreated()->assertJsonPath('task.status', 'Adicionado no backlog');
        $this->postJson("/api/tasks/{$rejected->id}/reject", ['reason' => 'Fora do escopo'])->assertOk()->assertJsonPath('task.status', 'Descontinuado');
    }

    public function test_approving_requires_moving_the_demand_and_creating_in_the_backlog(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();

        $this->actingAs($this->user(['funil' => ['view', 'move'], 'backlog' => ['view']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertForbidden();

        $this->assertDatabaseCount('tasks', 1);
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
            ->assertJsonPath('task.status', 'Recusado');

        $this->assertDatabaseHas('task_comments', ['task_id' => $demand->id, 'user_id' => $user->id, 'body' => 'Demanda recusada. Motivo: Já existe no produto.']);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'flow', 'to_value' => json_encode('rejected')]);
    }

    public function test_rejecting_requires_editing_and_commenting_on_the_demand(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);

        $this->actingAs($this->user(['funil' => ['view', 'comment']]))
            ->postJson("/api/tasks/{$demand->id}/reject", ['reason' => 'Não'])->assertForbidden();

        $this->assertSame('Novo', $demand->fresh()->status);
        $this->assertDatabaseCount('task_comments', 0);
    }

    public function test_planning_creates_the_task_in_tasks_linked_to_the_backlog_item_and_the_sprint(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create(['name' => 'Filtro por modelo']);
        $sprint = Sprint::factory()->create();
        $user = $this->user(['backlog' => ['view', 'move'], 'tarefas' => ['create']]);

        $response = $this->actingAs($user)->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertCreated()
            ->assertJsonPath('created.board', 'tarefas')->assertJsonPath('created.demandId', $item->id)
            ->assertJsonPath('created.name', 'Filtro por modelo')->assertJsonPath('created.sprints.0.id', $sprint->id)
            ->assertJsonPath('created.status', 'Backlog');

        $this->assertDatabaseHas('sprint_task', ['task_id' => $response->json('created.id'), 'sprint_id' => $sprint->id]);
        $this->assertDatabaseHas('task_events', ['task_id' => $item->id, 'field' => 'flow', 'to_value' => json_encode('planned')]);
    }

    public function test_planning_always_marks_the_task_as_planned_even_when_the_backlog_item_says_otherwise(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create(['planned' => 'Não Planejado']);
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['backlog' => ['view', 'move'], 'tarefas' => ['create']]));

        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $sprint->id])->assertCreated()
            ->assertJsonPath('created.planned', 'Planejada');
    }

    public function test_planning_without_status_uses_the_backlog_label_of_the_tasks_board(): void
    {
        $this->statuses(TaskBoard::Tasks, ['Em andamento', 'BACKLÓG', 'Concluído']);
        $first = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $second = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['backlog' => ['view', 'move'], 'tarefas' => ['create']]));

        $this->postJson("/api/tasks/{$first->id}/plan", ['sprint_id' => $sprint->id])->assertCreated()
            ->assertJsonPath('created.status', 'BACKLÓG');
        $this->postJson("/api/tasks/{$second->id}/plan", ['sprint_id' => $sprint->id, 'status' => 'Em andamento'])->assertCreated()
            ->assertJsonPath('created.status', 'Em andamento');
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

        $user->update(['board_permissions' => ['funil' => ['move'], 'backlog' => ['move'], 'tarefas' => ['create']]]);
        $this->postJson("/api/tasks/{$item->id}/plan", ['sprint_id' => $done->id])->assertUnprocessable()->assertJsonValidationErrors('sprint_id');
        $this->postJson("/api/tasks/{$item->id}/plan")->assertUnprocessable()->assertJsonValidationErrors('sprint_id');
        $this->postJson("/api/tasks/{$demand->id}/plan", ['sprint_id' => $open->id])->assertUnprocessable();
        $this->assertSame(0, Task::query()->where('board', 'tarefas')->count());
    }

    /**
     * @param  array<string, list<string>>  $permissions
     */
    private function user(array $permissions): User
    {
        return User::factory()->withScreens(Screen::RawData)->withBoardPermissions($permissions)->create();
    }

    /**
     * @param  list<string>  $labels
     */
    private function statuses(TaskBoard $board, array $labels): void
    {
        foreach ($labels as $position => $label) {
            TaskFieldOption::factory()->create(['board' => $board->value, 'label' => $label, 'position' => $position]);
        }
    }
}
