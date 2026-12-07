<?php

namespace Tests\Feature;

use App\Models\Epic;
use App\Models\Task;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EpicManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_progress_counts_implemented_tasks_and_hours_leaving_removed_and_archived_out(): void
    {
        $epic = Epic::factory()->create();
        Task::factory()->create(['epic_id' => $epic->id, 'status' => 'Implementado', 'estimate_hours' => 8, 'real_hours' => 10]);
        Task::factory()->create(['epic_id' => $epic->id, 'status' => 'Em progresso', 'estimate_hours' => 4, 'real_hours' => 1.5]);
        Task::factory()->create(['epic_id' => $epic->id, 'status' => 'Cancelado', 'estimate_hours' => 16]);
        Task::factory()->create(['epic_id' => $epic->id, 'status' => 'Implementado', 'estimate_hours' => 2, 'archived_at' => now()]);

        $response = $this->actingAs(User::factory()->withScreens(Screen::Epics, Screen::RawData)->create())->getJson(route('epics.index'));

        $response->assertOk()->assertJsonPath('epics.0.progress', ['done' => 1, 'total' => 2, 'percent' => 50, 'estimateHours' => 12, 'realHours' => 11.5]);
    }

    public function test_archived_epics_only_appear_when_requested(): void
    {
        $active = Epic::factory()->create();
        $archived = Epic::factory()->create(['archived_at' => now()]);
        $this->actingAs(User::factory()->withScreens(Screen::Epics)->create());

        $this->assertSame([$active->id], array_column($this->getJson(route('epics.index'))->json('epics'), 'id'));
        $this->assertEqualsCanonicalizing([$active->id, $archived->id], array_column($this->getJson(route('epics.index', ['archived' => 1]))->json('epics'), 'id'));
    }

    public function test_editor_creates_edits_archives_and_unarchives_an_epic(): void
    {
        $this->actingAs($this->editor());

        $id = $this->postJson(route('epics.store'), ['name' => 'Portal do cliente', 'starts_on' => '2026-12-01', 'ends_on' => '2027-02-26'])->assertCreated()->json('epic.id');
        $this->putJson(route('epics.update', $id), ['name' => 'Portal do cliente V2', 'status' => 'Em andamento', 'starts_on' => '2026-12-01', 'ends_on' => '2027-03-31'])->assertOk();
        $this->postJson(route('epics.archive', $id))->assertOk();
        $this->assertNotNull(Epic::find($id)->archived_at);
        $this->postJson(route('epics.unarchive', $id))->assertOk();

        $this->assertDatabaseHas('epics', ['id' => $id, 'name' => 'Portal do cliente V2', 'status' => 'Em andamento', 'archived_at' => null]);
    }

    public function test_end_date_cannot_come_before_start_date(): void
    {
        $this->actingAs($this->editor())
            ->postJson(route('epics.store'), ['name' => 'Portal', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ends_on');
    }

    public function test_writing_requires_the_update_cards_permission(): void
    {
        $epic = Epic::factory()->create();
        $task = Task::factory()->create(['epic_id' => $epic->id]);
        $this->actingAs(User::factory()->withScreens(Screen::Epics, Screen::RawData)->create());

        $this->postJson(route('epics.store'), ['name' => 'Novo'])->assertForbidden();
        $this->putJson(route('epics.update', $epic), ['name' => 'Outro'])->assertForbidden();
        $this->postJson(route('epics.archive', $epic))->assertForbidden();
        $this->deleteJson(route('epics.destroy', $epic))->assertForbidden();
        $this->postJson(route('epics.tasks.attach', $epic), ['task_ids' => [$task->id]])->assertForbidden();
        $this->deleteJson(route('epics.tasks.detach', [$epic, $task]))->assertForbidden();

        $this->assertModelExists($epic);
        $this->assertSame($epic->id, $task->fresh()->epic_id);
    }

    public function test_reading_requires_the_epics_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->getJson(route('epics.index'))->assertForbidden();
        $this->get(route('roadmap.own'))->assertForbidden();
    }

    public function test_linking_and_unlinking_tasks_records_the_change_in_the_task_history(): void
    {
        $previous = Epic::factory()->create();
        $epic = Epic::factory()->create();
        $task = Task::factory()->create(['epic_id' => $previous->id]);
        $editor = $this->boardEditor();
        Task::factory()->inBoard(TaskBoard::Funnel)->create(['epic_id' => $epic->id]);
        $this->actingAs($editor);

        $this->postJson(route('epics.tasks.attach', $epic), ['task_ids' => [$task->id]])->assertOk()->assertJsonCount(1, 'epic.tasks')->assertJsonPath('epic.tasks.0.id', $task->id);
        $this->deleteJson(route('epics.tasks.detach', [$epic, $task]))->assertOk()->assertJsonCount(0, 'epic.tasks')->assertJsonPath('epic.progress.total', 0);

        $this->assertNull($task->fresh()->epic_id);
        $events = $task->events()->where('field', 'epic_id')->get();
        $this->assertSame([[$previous->id, $epic->id], [$epic->id, null]], $events->map(fn ($event) => [$event->from_value, $event->to_value])->all());
        $this->assertSame([$editor->id, $editor->id], $events->pluck('user_id')->all());
    }

    public function test_deleting_an_epic_unlinks_its_tasks_with_history(): void
    {
        $epic = Epic::factory()->create();
        $task = Task::factory()->create(['epic_id' => $epic->id]);

        $this->actingAs($this->editor())->deleteJson(route('epics.destroy', $epic))->assertOk();

        $this->assertModelMissing($epic);
        $this->assertNull($task->fresh()->epic_id);
        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'epic_id']);
    }

    public function test_roadmap_page_loads_with_editing_only_for_editors(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Epics)->create())
            ->get(route('roadmap.own'))
            ->assertOk()
            ->assertSee('Roadmap próprio')
            ->assertDontSee('Novo épico');

        $this->actingAs($this->editor())->get(route('roadmap.own'))->assertOk()->assertSee('Novo épico');
    }

    public function test_listing_only_includes_visible_board_tasks_in_the_relation_and_progress(): void
    {
        $epic = Epic::factory()->create();
        $visible = Task::factory()->inBoard(TaskBoard::Tasks)->create(['epic_id' => $epic->id, 'status' => 'Implementado', 'estimate_hours' => 8, 'real_hours' => 10]);
        Task::factory()->inBoard(TaskBoard::Funnel)->create(['epic_id' => $epic->id, 'status' => 'Em progresso', 'estimate_hours' => 100, 'real_hours' => 40]);

        $response = $this->actingAs($this->boardEditor())->getJson(route('epics.index'));

        $response->assertOk()->assertJsonCount(1, 'epics.0.tasks')->assertJsonPath('epics.0.tasks.0.id', $visible->id)
            ->assertJsonPath('epics.0.progress', ['done' => 1, 'total' => 1, 'percent' => 100, 'estimateHours' => 8, 'realHours' => 10]);
    }

    public function test_epics_screen_without_tasks_access_returns_no_task_data_or_totals(): void
    {
        $epic = Epic::factory()->create();
        Task::factory()->create(['epic_id' => $epic->id, 'status' => 'Implementado', 'estimate_hours' => 8, 'real_hours' => 10]);

        $response = $this->actingAs(User::factory()->withScreens(Screen::Epics)->canUpdateItems()->create())->getJson(route('epics.index'));

        $response->assertOk()->assertJsonCount(0, 'epics.0.tasks')
            ->assertJsonPath('epics.0.progress', ['done' => 0, 'total' => 0, 'percent' => 0, 'estimateHours' => 0, 'realHours' => 0]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>}>
     */
    public static function epicMutations(): array
    {
        return [
            'editar' => ['PUT', 'update', ['name' => 'Atualizado']],
            'arquivar' => ['POST', 'archive', []],
            'desarquivar' => ['POST', 'unarchive', []],
        ];
    }

    /**
     * @param  array<string, string>  $payload
     */
    #[DataProvider('epicMutations')]
    public function test_mutation_responses_only_include_visible_board_tasks_and_progress(string $method, string $action, array $payload): void
    {
        $epic = Epic::factory()->create();
        $visible = Task::factory()->inBoard(TaskBoard::Tasks)->create(['epic_id' => $epic->id, 'status' => 'Implementado', 'estimate_hours' => 8, 'real_hours' => 10]);
        Task::factory()->inBoard(TaskBoard::Funnel)->create(['epic_id' => $epic->id, 'status' => 'Em progresso', 'estimate_hours' => 100, 'real_hours' => 40]);

        $response = $this->actingAs($this->boardEditor())->json($method, route('epics.'.$action, $epic), $payload);

        $response->assertOk()->assertJsonCount(1, 'epic.tasks')->assertJsonPath('epic.tasks.0.id', $visible->id)
            ->assertJsonPath('epic.progress', ['done' => 1, 'total' => 1, 'percent' => 100, 'estimateHours' => 8, 'realHours' => 10]);
        $this->assertDatabaseHas('tasks', ['id' => $visible->id, 'epic_id' => $epic->id]);
    }

    public function test_linking_a_batch_with_a_task_without_board_edit_permission_returns_403_without_changes(): void
    {
        $previous = Epic::factory()->create();
        $epic = Epic::factory()->create();
        $allowed = Task::factory()->inBoard(TaskBoard::Tasks)->create(['epic_id' => $previous->id]);
        $denied = Task::factory()->inBoard(TaskBoard::Backlog)->create(['epic_id' => $previous->id]);

        $this->actingAs($this->boardEditor())->postJson(route('epics.tasks.attach', $epic), ['task_ids' => [$allowed->id, $denied->id]])->assertForbidden();

        $this->assertDatabaseHas('tasks', ['id' => $allowed->id, 'epic_id' => $previous->id]);
        $this->assertDatabaseHas('tasks', ['id' => $denied->id, 'epic_id' => $previous->id]);
        $this->assertDatabaseMissing('task_events', ['field' => 'epic_id']);
    }

    public function test_unlinking_a_task_without_board_edit_permission_returns_403_without_changes(): void
    {
        $epic = Epic::factory()->create();
        $task = Task::factory()->inBoard(TaskBoard::Backlog)->create(['epic_id' => $epic->id]);

        $this->actingAs($this->boardEditor())->deleteJson(route('epics.tasks.detach', [$epic, $task]))->assertForbidden();

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'epic_id' => $epic->id]);
        $this->assertDatabaseMissing('task_events', ['task_id' => $task->id, 'field' => 'epic_id']);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function deniedTaskStates(): array
    {
        return ['ativa' => [false], 'excluida' => [true]];
    }

    #[DataProvider('deniedTaskStates')]
    public function test_deleting_an_epic_with_a_task_without_board_edit_permission_returns_403_without_unlinking_any_task(bool $trashed): void
    {
        $epic = Epic::factory()->create();
        $allowed = Task::factory()->inBoard(TaskBoard::Tasks)->create(['epic_id' => $epic->id]);
        $denied = Task::factory()->inBoard(TaskBoard::Backlog)->create(['epic_id' => $epic->id]);
        if ($trashed) {
            $denied->delete();
        }

        $this->actingAs($this->boardEditor())->deleteJson(route('epics.destroy', $epic))->assertForbidden();

        $this->assertModelExists($epic);
        $this->assertDatabaseHas('tasks', ['id' => $allowed->id, 'epic_id' => $epic->id]);
        $this->assertDatabaseHas('tasks', ['id' => $denied->id, 'epic_id' => $epic->id]);
        $this->assertDatabaseMissing('task_events', ['field' => 'epic_id']);
    }

    public function test_unlinking_an_editable_task_from_another_epic_keeps_the_existing_link(): void
    {
        $epic = Epic::factory()->create();
        $other = Epic::factory()->create();
        $task = Task::factory()->inBoard(TaskBoard::Tasks)->create(['epic_id' => $other->id]);

        $this->actingAs($this->boardEditor())->deleteJson(route('epics.tasks.detach', [$epic, $task]))->assertOk()->assertJsonCount(0, 'epic.tasks');

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'epic_id' => $other->id]);
        $this->assertDatabaseMissing('task_events', ['task_id' => $task->id, 'field' => 'epic_id']);
    }

    private function boardEditor(): User
    {
        return User::factory()->withScreens(Screen::Epics, Screen::RawData)->canUpdateItems()
            ->withBoardPermissions(['tarefas' => ['view', 'edit'], 'backlog' => ['view'], 'funil' => []])->create();
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::Epics, Screen::RawData)->canUpdateItems()->create();
    }
}
