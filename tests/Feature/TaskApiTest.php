<?php

namespace Tests\Feature;

use App\Models\Epic;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TaskApiTest extends TestCase
{
    use RefreshDatabase;

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
    }

    public function test_reading_requires_the_tasks_screen(): void
    {
        $task = Task::factory()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Firefighter)->create());

        $this->getJson('/api/tasks')->assertForbidden();
        $this->getJson("/api/tasks/{$task->id}")->assertForbidden();
    }

    public function test_writing_requires_the_update_cards_permission(): void
    {
        $task = Task::factory()->create(['name' => 'Original']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        $this->postJson('/api/tasks', ['board' => 'tarefas', 'name' => 'Nova'])->assertForbidden();
        $this->patchJson("/api/tasks/{$task->id}", ['name' => 'Outro'])->assertForbidden();
        $this->deleteJson("/api/tasks/{$task->id}")->assertForbidden();

        $this->assertSame(['Original'], Task::query()->pluck('name')->all());
    }

    public function test_creating_a_task_with_assignees_and_sprints(): void
    {
        $this->actingAs($editor = $this->editor());
        $ana = User::factory()->create(['name' => 'Ana']);
        $sprint = Sprint::factory()->create();
        $epic = Epic::factory()->create(['name' => 'Checkout']);
        Task::factory()->create(['position' => 4]);

        $response = $this->postJson('/api/tasks', [
            'board' => 'tarefas', 'name' => 'Corrigir login', 'type' => 'Bug', 'estimate_hours' => 6,
            'epic_id' => $epic->id, 'assignees' => [$ana->id], 'sprints' => [$sprint->id],
        ]);

        $response->assertCreated()
            ->assertJsonPath('task.name', 'Corrigir login')
            ->assertJsonPath('task.estimateHours', 6)
            ->assertJsonPath('task.epic.name', 'Checkout')
            ->assertJsonPath('task.assignees.0.name', 'Ana')
            ->assertJsonPath('task.sprints.0.id', $sprint->id)
            ->assertJsonPath('task.createdBy.id', $editor->id)
            ->assertJsonPath('task.position', 5);
        $task = Task::query()->findOrFail($response->json('task.id'));
        $this->assertSame([$ana->id], $task->assignees()->pluck('users.id')->all());
        $this->assertSame($editor->id, $task->events()->where('field', 'assignees')->value('user_id'));
    }

    public function test_a_task_that_gets_a_sprint_outside_the_planning_is_unplanned_and_keeps_a_filled_value(): void
    {
        $this->actingAs($this->editor());
        $sprint = Sprint::factory()->create();
        $planned = Task::factory()->create(['planned' => 'Planejada']);

        $this->postJson('/api/tasks', ['board' => 'tarefas', 'name' => 'Ticket', 'sprints' => [$sprint->id]])->assertCreated()
            ->assertJsonPath('task.planned', 'Não Planejado');
        $this->patchJson("/api/tasks/{$planned->id}", ['sprints' => [$sprint->id]])->assertOk()
            ->assertJsonPath('task.planned', 'Planejada');
    }

    public function test_the_planned_field_cannot_be_cleared_while_the_task_has_a_sprint(): void
    {
        $this->actingAs($this->editor());
        $task = Task::factory()->create(['planned' => 'Planejada']);
        $task->sprints()->attach(Sprint::factory()->create());

        $this->patchJson("/api/tasks/{$task->id}", ['planned' => null])->assertUnprocessable()->assertJsonValidationErrors('planned');
        $this->assertSame('Planejada', $task->refresh()->planned);

        $this->patchJson("/api/tasks/{$task->id}", ['planned' => null, 'sprints' => []])->assertOk()
            ->assertJsonPath('task.planned', null);
    }

    public function test_creating_requires_board_and_name(): void
    {
        $this->actingAs($this->editor());

        $this->postJson('/api/tasks', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['board' => 'Informe a etapa.', 'name' => 'Informe o nome.']);
    }

    public function test_imported_assignees_remain_on_the_task_after_local_reassignment(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create([
            'monday_item_id' => '970000',
            'monday_people' => [['id' => '980000', 'name' => 'Pessoa do histórico']],
        ]);

        $this->actingAs($editor)->getJson("/api/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('task.assignees', [])
            ->assertJsonPath('task.historicalAssignees', ['Pessoa do histórico']);

        $this->patchJson("/api/tasks/{$task->id}", ['assignees' => [$editor->id]])
            ->assertOk()->assertJsonPath('task.assignees.0.id', $editor->id)
            ->assertJsonPath('task.historicalAssignees', ['Pessoa do histórico']);

        $this->postJson('/api/tasks', ['board' => 'tarefas', 'name' => 'Nova', 'assignees' => [980000]])
            ->assertUnprocessable()->assertJsonValidationErrors('assignees.0');

        $copy = $this->postJson("/api/tasks/{$task->id}/duplicate")->assertCreated()
            ->assertJsonPath('task.historicalAssignees', []);
        $this->assertNull(Task::query()->findOrFail($copy->json('task.id'))->monday_people);
    }

    public function test_partial_update_changes_only_the_sent_fields_and_records_history(): void
    {
        $task = Task::factory()->create(['name' => 'Antes', 'client' => 'ACME', 'priority' => 'Alta']);
        [$ana, $bruno] = User::factory()->count(2)->create();
        $task->syncAssignees([$ana->id]);
        $this->actingAs($editor = $this->editor());

        $this->patchJson("/api/tasks/{$task->id}", ['name' => 'Depois', 'assignees' => [$bruno->id]])
            ->assertOk()
            ->assertJsonPath('task.name', 'Depois')
            ->assertJsonPath('task.client', 'ACME')
            ->assertJsonPath('task.assignees.0.id', $bruno->id);

        $this->assertSame('Alta', $task->fresh()->priority);
        $this->assertSame(['Antes', 'Depois'], [$task->events()->where('field', 'name')->first()->from_value, $task->events()->where('field', 'name')->first()->to_value]);
        $this->assertSame($editor->id, $task->events()->where('field', 'assignees')->reorder()->latest('id')->value('user_id'));
    }

    public function test_status_type_and_priority_must_be_options_of_the_global_catalog_when_it_has_options(): void
    {
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Backlog']);
        TaskFieldOption::factory()->create(['field' => 'priority', 'board' => null, 'label' => 'Alta']);
        $task = Task::factory()->create();
        $this->actingAs($this->editor());

        $this->patchJson("/api/tasks/{$task->id}", ['status' => 'Inventado', 'priority' => 'Urgentíssima'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'status' => 'O status "Inventado" não é uma opção válida.',
                'priority' => 'A prioridade "Urgentíssima" não é uma opção válida.',
            ]);
        $this->patchJson("/api/tasks/{$task->id}", ['status' => 'Backlog', 'priority' => 'Alta', 'type' => 'Qualquer tipo'])->assertOk();
    }

    public function test_listing_filters_by_board_status_assignee_sprint_epic_and_text(): void
    {
        $ana = User::factory()->create();
        $sprint = Sprint::factory()->create();
        $epic = Epic::factory()->create();
        $match = Task::factory()->create(['name' => 'Ajustar relatório de vendas', 'status' => 'Em progresso', 'epic_id' => $epic->id]);
        $match->syncAssignees([$ana->id]);
        $match->syncSprints([$sprint->id]);
        Task::factory()->create(['name' => 'Ajustar relatório de compras', 'status' => 'Em progresso', 'epic_id' => $epic->id]);
        Task::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Ajustar relatório de vendas no funil']);
        $this->actingAs($this->editor());

        $this->getJson("/api/tasks?board=tarefas&status=Em%20progresso&assignee={$ana->id}&sprint={$sprint->id}&epic={$epic->id}&search=vendas")
            ->assertOk()
            ->assertJsonCount(1, 'tasks')
            ->assertJsonPath('tasks.0.id', $match->id)
            ->assertJsonPath('pagination.total', 1);
    }

    public function test_sprint_filter_paginates_only_active_tasks_of_the_requested_board_and_sprint(): void
    {
        [$current, $previous] = Sprint::factory()->count(2)->create();
        $onlyCurrent = Task::factory()->create(['position' => 1]);
        $shared = Task::factory()->create(['position' => 2]);
        $onlyPrevious = Task::factory()->create(['position' => 3]);
        $unassigned = Task::factory()->create();
        $onlyCurrent->syncSprints([$current->id]);
        $shared->syncSprints([$current->id, $previous->id]);
        $onlyPrevious->syncSprints([$previous->id]);
        Task::factory()->create(['archived_at' => now()])->syncSprints([$current->id]);
        Task::factory()->inBoard(TaskBoard::Backlog)->create()->syncSprints([$current->id]);

        $this->actingAs($this->editor());

        $this->getJson("/api/tasks?board=tarefas&per_page=1&page=1&sprint={$current->id}")->assertOk()
            ->assertJsonPath('pagination.total', 2)->assertJsonPath('tasks.0.id', $onlyCurrent->id);
        $this->getJson("/api/tasks?board=tarefas&per_page=1&page=2&sprint={$current->id}")->assertOk()
            ->assertJsonPath('tasks.0.id', $shared->id);
        $this->getJson("/api/tasks?board=tarefas&sprint={$previous->id}")->assertOk()
            ->assertJsonPath('pagination.total', 2)->assertJsonPath('tasks.0.id', $shared->id)->assertJsonPath('tasks.1.id', $onlyPrevious->id);

        $filter = json_encode(['conjunction' => 'and', 'rules' => [['column' => 'sprints', 'operator' => 'empty']]]);
        $this->getJson('/api/tasks?board=tarefas&filter='.urlencode($filter))->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('tasks.0.id', $unassigned->id);
    }

    public function test_listing_can_include_short_plain_text_previews_for_the_unified_table(): void
    {
        $this->actingAs(User::factory()->create());
        Task::factory()->create([
            'description' => '<p>Primeira parte.</p><p>Segunda parte.</p>',
            'requirements' => '<p>'.str_repeat('x', 200).'</p>',
        ]);

        $this->getJson('/api/tasks')->assertOk()->assertJsonMissingPath('tasks.0.description');
        $this->getJson('/api/tasks?previews=1')->assertOk()
            ->assertJsonPath('tasks.0.description', 'Primeira parte. Segunda parte.')
            ->assertJsonPath('tasks.0.requirements', str_repeat('x', 160).'...');
    }

    public function test_listing_hides_archived_and_deleted_tasks_unless_asked(): void
    {
        $active = Task::factory()->create();
        $archived = Task::factory()->create(['archived_at' => now()]);
        $deleted = Task::factory()->create();
        $deleted->delete();
        $this->actingAs($this->editor());

        $this->getJson('/api/tasks')->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', $active->id);
        $this->getJson('/api/tasks?archived=1')->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', $archived->id);
        $this->getJson('/api/tasks?archived=only')->assertJsonPath('tasks.*.id', [$archived->id]);
        $this->getJson('/api/tasks?archived=active')->assertJsonPath('tasks.*.id', [$active->id]);
        $this->getJson('/api/tasks?archived=0')->assertJsonPath('tasks.*.id', [$active->id]);
        $this->getJson('/api/tasks?archived=all')->assertJsonPath('tasks.*.id', [$active->id, $archived->id]);
        $this->getJson('/api/tasks?archived=algumas')->assertUnprocessable()->assertJsonValidationErrors('archived');
        $this->getJson('/api/tasks?trashed=1')->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', $deleted->id);
    }

    public function test_listing_paginates_without_one_query_per_task(): void
    {
        $ana = User::factory()->create();
        $sprint = Sprint::factory()->create();
        Task::factory()->count(5)->create()->each(function (Task $task) use ($ana, $sprint): void {
            $task->syncAssignees([$ana->id]);
            $task->syncSprints([$sprint->id]);
        });
        $this->actingAs($this->editor());
        $this->getJson('/api/tasks?per_page=2');

        DB::enableQueryLog();
        $page = $this->getJson('/api/tasks?per_page=2&page=2');
        $queriesForTwo = count(DB::getQueryLog());
        DB::flushQueryLog();
        $this->getJson('/api/tasks?per_page=5');

        $page->assertJsonCount(2, 'tasks')->assertJsonPath('pagination.lastPage', 3);
        $this->assertSame($queriesForTwo, count(DB::getQueryLog()));
    }

    public function test_showing_a_task_brings_demand_derived_counts_and_history(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Pedido do cliente']);
        $task = Task::factory()->create(['demand_id' => $demand->id]);
        $derived = Task::factory()->create(['demand_id' => $task->id]);
        TaskComment::factory()->count(2)->create(['task_id' => $task->id]);
        $task->update(['status' => 'Em teste']);
        $this->actingAs($this->editor());

        $this->getJson("/api/tasks/{$task->id}")
            ->assertOk()
            ->assertJsonPath('task.demand.name', 'Pedido do cliente')
            ->assertJsonPath('task.derived.0.id', $derived->id)
            ->assertJsonPath('task.commentsCount', 2)
            ->assertJsonPath('task.history.0.field', 'status')
            ->assertJsonPath('task.history.0.to', 'Em teste');
    }

    public function test_the_board_of_a_task_no_longer_changes_and_the_move_routes_are_gone(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Aprovado']);
        $this->actingAs($this->editor());

        $this->patchJson("/api/tasks/{$task->id}", ['board' => 'backlog'])
            ->assertUnprocessable()->assertJsonValidationErrors(['board' => 'A etapa da task não muda pela edição: use Aprovar, Encaminhar para Sustentação ou Levar para execução.']);
        $this->postJson("/api/tasks/{$task->id}/move", ['board' => 'backlog'])->assertNotFound();
        $this->getJson('/api/tasks/move-preview?ids[]='.$task->id.'&to=backlog')->assertNotFound();
        $this->postJson('/api/tasks/move-bulk', ['ids' => [$task->id], 'to' => 'backlog'])->assertNotFound();
        $this->actingAs(User::factory()->withScreens(Screen::Settings, Screen::RawData)->create())
            ->getJson('/api/settings/board-field-mappings')->assertNotFound();

        $this->assertSame(TaskBoard::Funnel, $task->fresh()->board);
    }

    public function test_generating_a_task_from_a_demand_moves_the_demand_itself_to_execution_keeping_the_fields(): void
    {
        TaskFieldOption::factory()->create(['field' => 'type', 'board' => null, 'label' => 'Melhoria']);
        $demand = Task::factory()->inBoard(TaskBoard::Backlog)->create([
            'name' => 'Exportar PDF', 'type' => 'Ideia', 'priority' => 'Alta', 'client' => 'ACME', 'description' => 'Detalhes',
        ]);
        $this->actingAs($this->editor());

        $this->postJson("/api/tasks/{$demand->id}/generate", ['name' => 'Exportar PDF do relatório'])->assertOk()
            ->assertJsonPath('task.id', $demand->id)
            ->assertJsonPath('task.board', 'tarefas')
            ->assertJsonPath('task.name', 'Exportar PDF do relatório')
            ->assertJsonPath('task.priority', 'Alta')
            ->assertJsonPath('task.client', 'ACME')
            ->assertJsonPath('task.description', 'Detalhes')
            ->assertJsonPath('task.type', 'Ideia');
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_only_funnel_and_backlog_demands_generate_tasks(): void
    {
        $task = Task::factory()->create();
        $this->actingAs($this->editor());

        $this->postJson("/api/tasks/{$task->id}/generate")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task' => 'Esta task já está em execução.']);
    }

    public function test_reordering_sets_the_position_by_the_order_sent(): void
    {
        [$first, $second, $third] = Task::factory()->count(3)->create();
        $funnel = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $this->actingAs($this->editor());

        $this->postJson('/api/tasks/reorder', ['board' => 'tarefas', 'ids' => [$funnel->id]])
            ->assertJsonValidationErrors(['ids' => 'Task não encontrada nesta etapa.']);
        $this->postJson('/api/tasks/reorder', ['board' => 'tarefas', 'ids' => [$third->id, $first->id, $second->id]])->assertOk();

        $this->getJson('/api/tasks?board=tarefas')->assertJsonPath('tasks.*.id', [$third->id, $first->id, $second->id]);
    }

    public function test_reordering_accepts_a_board_with_more_than_a_thousand_tasks(): void
    {
        $ids = Task::withoutEvents(fn () => Task::factory()->count(1030)->create())->pluck('id')->reverse()->values()->all();
        $this->actingAs($this->editor());

        $this->postJson('/api/tasks/reorder', ['board' => 'tarefas', 'ids' => $ids])->assertOk()->assertJsonPath('reordered', 1030);

        $this->assertSame(0, Task::query()->find($ids[0])->position);
    }

    public function test_duplicating_copies_fields_assignees_and_sprints_but_not_history_or_comments(): void
    {
        $ana = User::factory()->create();
        $sprint = Sprint::factory()->create();
        $task = Task::factory()->create(['name' => 'Tela de login', 'client' => 'ACME', 'monday_item_id' => '123']);
        $task->syncAssignees([$ana->id]);
        $task->syncSprints([$sprint->id]);
        $task->update(['status' => 'Em teste']);
        TaskComment::factory()->create(['task_id' => $task->id]);
        $this->actingAs($this->editor());

        $response = $this->postJson("/api/tasks/{$task->id}/duplicate");

        $response->assertCreated()
            ->assertJsonPath('task.name', 'Tela de login (cópia)')
            ->assertJsonPath('task.client', 'ACME')
            ->assertJsonPath('task.status', 'Em teste')
            ->assertJsonPath('task.mondayItemId', null)
            ->assertJsonPath('task.assignees.0.id', $ana->id)
            ->assertJsonPath('task.sprints.0.id', $sprint->id)
            ->assertJsonPath('task.commentsCount', 0);
        $copy = Task::query()->findOrFail($response->json('task.id'));
        $this->assertSame(0, $copy->events()->where('field', 'status')->count());
    }

    public function test_archiving_and_unarchiving_are_recorded_in_the_history(): void
    {
        $task = Task::factory()->create();
        $this->actingAs($this->editor());

        $this->postJson("/api/tasks/{$task->id}/archive")->assertOk()->assertJsonPath('task.archivedAt', fn (?string $at): bool => $at !== null);
        $this->postJson("/api/tasks/{$task->id}/unarchive")->assertOk()->assertJsonPath('task.archivedAt', null);

        $events = $task->events()->where('field', 'archived_at')->get();
        $this->assertCount(2, $events);
        $this->assertNull($events[0]->from_value);
        $this->assertNull($events[1]->to_value);
    }

    public function test_deleting_is_soft_and_can_be_restored(): void
    {
        $task = Task::factory()->create();
        $this->actingAs($this->editor());

        $this->deleteJson("/api/tasks/{$task->id}")->assertOk();
        $this->assertSoftDeleted($task);
        $this->getJson("/api/tasks/{$task->id}")->assertNotFound();

        $this->postJson("/api/tasks/{$task->id}/restore")->assertOk()->assertJsonPath('task.deletedAt', null);
        $this->assertNotSoftDeleted($task);
        $this->assertSame(['deleted', 'restored'], $task->events()->whereIn('field', ['deleted', 'restored'])->pluck('field')->all());
    }
}
