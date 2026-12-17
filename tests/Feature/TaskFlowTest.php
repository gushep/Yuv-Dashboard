<?php

namespace Tests\Feature;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
            ->assertJsonPath('task.status', 'Roadmap')->assertJsonPath('task.client', 'ARQIA')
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
            ->postJson("/api/tasks/{$demand->id}/approve")->assertOk()->assertJsonPath('task.status', 'Roadmap');
    }

    public function test_priority_follows_to_the_target_label_that_differs_only_by_accent_or_case_when_approving_and_planning(): void
    {
        foreach (['Média', 'Crítico', 'Alta'] as $label) {
            TaskFieldOption::factory()->create(['field' => 'priority', 'board' => null, 'label' => $label]);
        }
        $critical = Task::factory()->inBoard(TaskBoard::Funnel)->create(['priority' => 'Critico']);
        $medium = Task::factory()->inBoard(TaskBoard::Funnel)->create(['priority' => 'media']);
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['funil' => ['view', 'move'], 'backlog' => ['view', 'move', 'edit', 'create'], 'tarefas' => ['create']]));

        $this->postJson("/api/tasks/{$critical->id}/approve")->assertOk()->assertJsonPath('task.priority', 'Crítico');
        $this->postJson("/api/tasks/{$medium->id}/approve")->assertOk()->assertJsonPath('task.priority', 'Média');
        $this->patchJson("/api/tasks/{$medium->id}", ['sprints' => [$sprint->id]])->assertOk()->assertJsonPath('task.priority', 'Média');
    }

    public function test_decisions_cannot_be_repeated_and_approving_requires_create_permission(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $this->actingAs($this->user(['funil' => ['view', 'edit']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertForbidden();
        $this->actingAs($this->user(['funil' => ['view', 'create']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertForbidden();
        $this->actingAs($this->user(['funil' => ['view', 'edit', 'create', 'comment']]))
            ->postJson("/api/tasks/{$demand->id}/approve")->assertOk();
        $this->postJson("/api/tasks/{$demand->id}/reject", ['reason' => 'Outro motivo'])->assertUnprocessable();
        $this->getJson("/api/tasks/{$demand->id}")->assertJsonPath('task.can.approve', false)->assertJsonMissingPath('task.can.plan');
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
            ->assertJsonPath('task.status', 'Cancelado')->assertJsonPath('task.board', 'funil');

        $this->assertDatabaseHas('task_comments', ['task_id' => $demand->id, 'user_id' => $user->id, 'body' => 'Demanda recusada. Motivo: Já existe no produto.']);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'flow', 'to_value' => json_encode('rejected')]);
    }

    public function test_rejecting_uses_the_label_of_the_funnel_imported_from_monday(): void
    {
        Notification::fake();
        $this->statuses(TaskBoard::Funnel, ['Validado', 'Novo', 'Aguardando Validação', 'Descontinuado', 'Adicionado no backlog']);
        $rejected = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);

        $this->actingAs($this->user(['funil' => ['view', 'edit', 'comment']]))
            ->postJson("/api/tasks/{$rejected->id}/reject", ['reason' => 'Fora do escopo'])->assertOk()->assertJsonPath('task.status', 'Cancelado');
    }

    public function test_rejecting_requires_editing_and_commenting_on_the_demand(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);

        $this->actingAs($this->user(['funil' => ['view', 'comment']]))
            ->postJson("/api/tasks/{$demand->id}/reject", ['reason' => 'Não'])->assertForbidden();

        $this->assertSame('Novo', $demand->fresh()->status);
        $this->assertDatabaseCount('task_comments', 0);
    }

    public function test_setting_sprint_moves_the_card_itself_into_execution_as_to_do(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog']);
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['backlog' => ['view', 'edit']]))
            ->patchJson("/api/tasks/{$item->id}", ['sprints' => [$sprint->id]])->assertOk()
            ->assertJsonPath('task.id', $item->id)->assertJsonPath('task.board', 'tarefas')
            ->assertJsonPath('task.status', 'A fazer')->assertJsonPath('task.sprints.0.id', $sprint->id);
        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseHas('task_events', ['task_id' => $item->id, 'field' => 'board', 'from_value' => json_encode('backlog'), 'to_value' => json_encode('tarefas')]);
    }

    public function test_changing_status_requires_confirmation_before_leaving_sprint_and_posts_comment(): void
    {
        $item = Task::factory()->create(['status' => 'Em andamento']);
        $sprint = Sprint::factory()->create(['name' => 'Sprint 40']);
        $item->syncSprints([$sprint->id]);
        $this->actingAs($this->user(['tarefas' => ['view', 'edit']]));
        $this->patchJson("/api/tasks/{$item->id}", ['status' => 'Roadmap', 'sprints' => []])->assertConflict()->assertJsonPath('code', 'leaves_sprint');
        $this->assertSame('Em andamento', $item->fresh()->status);
        $this->assertDatabaseHas('sprint_task', ['task_id' => $item->id, 'sprint_id' => $sprint->id]);
        $this->assertDatabaseCount('task_comments', 0);
        $this->patchJson("/api/tasks/{$item->id}", ['status' => 'Roadmap', 'confirm_leave_sprint' => true])->assertOk()
            ->assertJsonPath('task.status', 'Roadmap')->assertJsonPath('task.board', 'backlog')->assertJsonPath('task.sprints', []);
        $this->assertDatabaseHas('task_comments', ['task_id' => $item->id, 'body' => 'Saiu da Sprint 40 ao mudar o status para Roadmap.']);
    }

    public function test_adding_sprint_with_explicit_backlog_status_becomes_to_do_without_exit_confirmation(): void
    {
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Roadmap']);
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['backlog' => ['view', 'edit']]))
            ->patchJson("/api/tasks/{$item->id}", ['sprints' => [$sprint->id], 'status' => 'Backlog'])->assertOk()
            ->assertJsonPath('task.status', 'A fazer')->assertJsonPath('task.board', 'tarefas');
    }

    public function test_support_forwarding_requires_permission_and_moves_triage_into_current_sprint(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $sprint = Sprint::factory()->create(['starts_on' => '2026-12-14', 'ends_on' => '2026-12-25']);
        $item = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $this->postJson("/api/tasks/{$item->id}/support")->assertUnauthorized();
        $this->actingAs($this->user(['funil' => ['view', 'edit']]))
            ->postJson("/api/tasks/{$item->id}/support")->assertForbidden();
        $this->actingAs($this->user(['funil' => ['view', 'edit', 'create']]))
            ->postJson("/api/tasks/{$item->id}/support")->assertOk()
            ->assertJsonPath('task.type', 'Suporte')->assertJsonPath('task.status', 'A fazer')
            ->assertJsonPath('task.board', 'tarefas')->assertJsonPath('task.sprints.0.id', $sprint->id);
        $this->postJson("/api/tasks/{$item->id}/support")->assertUnprocessable();
        $this->postJson("/api/tasks/{$item->id}/plan")->assertNotFound();
    }

    public function test_bulk_status_confirmation_prevents_partial_writes(): void
    {
        $first = Task::factory()->create(['status' => 'Em andamento']);
        $second = Task::factory()->create(['status' => 'A fazer']);
        $sprint = Sprint::factory()->create();
        $second->syncSprints([$sprint->id]);
        $this->actingAs($this->user(['tarefas' => ['view', 'edit']]));
        $data = ['ids' => [$first->id, $second->id], 'field' => 'status', 'value' => 'Roadmap'];
        $this->postJson('/api/tasks/bulk-update', $data)->assertConflict()->assertJsonPath('code', 'leaves_sprint');
        $this->assertSame('Em andamento', $first->fresh()->status);
        $this->postJson('/api/tasks/bulk-update', [...$data, 'confirm_leave_sprint' => true])->assertOk()->assertJsonPath('summary.updated', 2);
        $this->assertSame('Roadmap', $first->fresh()->status);
        $this->assertSame(0, $second->sprints()->count());
    }

    public function test_creating_with_sprint_enters_execution_as_to_do(): void
    {
        $sprint = Sprint::factory()->create();
        $this->actingAs($this->user(['funil' => ['view', 'create']]))
            ->postJson('/api/tasks', ['board' => 'funil', 'name' => 'Nova tarefa', 'status' => 'Novo', 'sprints' => [$sprint->id]])
            ->assertCreated()->assertJsonPath('task.status', 'A fazer')->assertJsonPath('task.board', 'tarefas');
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
