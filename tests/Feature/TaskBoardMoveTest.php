<?php

namespace Tests\Feature;

use App\Models\BoardFieldMapping;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskBoardMoveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Novo', 'Em Análise', 'Pronto para sprint'] as $position => $label) {
            TaskFieldOption::factory()->create(['field' => 'status', 'board' => 'backlog', 'label' => $label, 'position' => $position]);
        }
        foreach (['Melhoria', 'Bug'] as $position => $label) {
            TaskFieldOption::factory()->create(['field' => 'type', 'board' => 'backlog', 'label' => $label, 'position' => $position]);
        }
    }

    public function test_preview_compares_each_value_with_the_destination_options(): void
    {
        $equivalent = Task::factory()->create(['status' => 'em analise', 'type' => 'Melhoria', 'priority' => 'Alta']);
        $missing = Task::factory()->create(['status' => 'Pronto', 'type' => 'Débito', 'priority' => 'Alta']);
        $missing->syncSprints([Sprint::factory()->create()->id], null);
        $this->actingAs($this->mover());

        $response = $this->getJson('/api/tasks/move-preview?'.http_build_query(['ids' => [$equivalent->id, $missing->id], 'to' => 'backlog']))->assertOk();

        $response->assertJsonPath('toLabel', 'Backlog')
            ->assertJsonPath('fields.0.field', 'status')
            ->assertJsonPath('fields.0.values.0.value', 'em analise')
            ->assertJsonPath('fields.0.values.0.match', 'equivalent')
            ->assertJsonPath('fields.0.values.0.target', 'Em Análise')
            ->assertJsonPath('fields.0.values.1.match', 'missing')
            ->assertJsonPath('fields.0.values.1.suggestion', 'Pronto para sprint')
            ->assertJsonPath('fields.1.values.0.match', 'equal')
            ->assertJsonPath('fields.1.values.1.value', 'Débito')
            ->assertJsonPath('fields.1.values.1.match', 'missing')
            ->assertJsonPath('fields.2.free', true)
            ->assertJsonPath('fields.2.values.0.match', 'free')
            ->assertJsonPath('fields.2.values.0.count', 2)
            ->assertJsonPath('boardOnly.0.field', 'sprints')
            ->assertJsonPath('boardOnly.0.count', 1)
            ->assertJsonPath('tasks.0.allowed', true);
    }

    public function test_preview_uses_saved_mapping_and_explains_which_tasks_cannot_move(): void
    {
        BoardFieldMapping::factory()->create(['from_board' => TaskBoard::Tasks, 'to_board' => TaskBoard::Backlog, 'field' => 'status', 'from_value' => 'Fazendo', 'to_value' => 'Novo']);
        $movable = Task::factory()->create(['status' => 'Fazendo']);
        $alreadyThere = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Novo']);
        $locked = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Fazendo']);
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions([
            'tarefas' => ['move'], 'backlog' => ['create'], 'funil' => ['view'],
        ])->create();
        $this->actingAs($user);

        $response = $this->getJson('/api/tasks/move-preview?'.http_build_query(['ids' => [$movable->id, $alreadyThere->id, $locked->id, 999999], 'to' => 'backlog']))->assertOk();

        $response->assertJsonPath('fields.0.values.0.match', 'saved')
            ->assertJsonPath('fields.0.values.0.target', 'Novo')
            ->assertJsonPath('fields.0.values.0.count', 1)
            ->assertJsonPath('tasks.1.reason', 'same_board')
            ->assertJsonPath('tasks.2.reason', 'forbidden')
            ->assertJsonPath('tasks.3.reason', 'not_found')
            ->assertJsonPath('tasks.3.name', null);
    }

    public function test_bulk_move_applies_the_mapping_records_history_and_summarizes_skipped_tasks(): void
    {
        $mapped = Task::factory()->create(['status' => 'Fazendo', 'type' => 'Débito']);
        $equivalent = Task::factory()->create(['status' => 'em analise', 'type' => 'Bug']);
        $locked = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions([
            'tarefas' => ['move'], 'backlog' => ['create'], 'funil' => ['view'],
        ])->create();
        $this->actingAs($user);

        $response = $this->postJson('/api/tasks/move-bulk', [
            'ids' => [$mapped->id, $equivalent->id, $locked->id],
            'to' => 'backlog',
            'mapping' => ['status' => ['Fazendo' => 'Pronto para sprint']],
        ])->assertOk();

        $response->assertJsonPath('summary', ['moved' => 2, 'skipped' => 1])
            ->assertJsonPath('skipped.0.id', $locked->id)
            ->assertJsonPath('skipped.0.reason', 'forbidden');
        $this->assertDatabaseHas('tasks', ['id' => $mapped->id, 'board' => 'backlog', 'status' => 'Pronto para sprint', 'type' => null]);
        $this->assertDatabaseHas('tasks', ['id' => $equivalent->id, 'board' => 'backlog', 'status' => 'Em Análise', 'type' => 'Bug']);
        $this->assertDatabaseHas('tasks', ['id' => $locked->id, 'board' => 'funil']);
        $history = $mapped->events()->where('user_id', $user->id)->get()->map(fn ($event): array => [$event->field, $event->from_value, $event->to_value])->all();
        $this->assertContains(['board', 'tarefas', 'backlog'], $history);
        $this->assertContains(['status', 'Fazendo', 'Pronto para sprint'], $history);
        $this->assertContains(['type', 'Débito', null], $history);
    }

    public function test_bulk_move_uses_saved_mappings_and_can_keep_values_without_match(): void
    {
        BoardFieldMapping::factory()->create(['from_board' => TaskBoard::Tasks, 'to_board' => TaskBoard::Backlog, 'field' => 'status', 'from_value' => 'Fazendo', 'to_value' => 'Novo']);
        $task = Task::factory()->create(['status' => 'Fazendo', 'type' => 'Débito']);
        $this->actingAs($this->mover());

        $this->postJson('/api/tasks/move-bulk', ['ids' => [$task->id], 'to' => 'backlog', 'keep_unmapped' => true])
            ->assertOk()->assertJsonPath('moved.0.status', 'Novo');

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'board' => 'backlog', 'status' => 'Novo', 'type' => 'Débito']);
    }

    public function test_bulk_move_rejects_destination_values_outside_the_board_options(): void
    {
        $task = Task::factory()->create(['status' => 'Fazendo']);
        $this->actingAs($this->mover());

        $this->postJson('/api/tasks/move-bulk', ['ids' => [$task->id], 'to' => 'backlog', 'mapping' => ['status' => ['Fazendo' => 'Inventado'], 'client' => []]])
            ->assertUnprocessable()->assertJsonValidationErrors(['mapping.status', 'mapping']);

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'board' => 'tarefas']);
    }

    public function test_bulk_move_needs_move_on_origin_and_create_on_destination(): void
    {
        $task = Task::factory()->create();
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['move'], 'backlog' => ['view']])->create();
        $this->actingAs($user);

        $this->postJson('/api/tasks/move-bulk', ['ids' => [$task->id], 'to' => 'backlog'])
            ->assertOk()->assertJsonPath('summary', ['moved' => 0, 'skipped' => 1])->assertJsonPath('skipped.0.reason', 'forbidden');
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'board' => 'tarefas']);

        $user->update(['board_permissions' => ['tarefas' => ['view'], 'backlog' => ['create']]]);
        $this->postJson('/api/tasks/move-bulk', ['ids' => [$task->id], 'to' => 'backlog'])->assertJsonPath('skipped.0.reason', 'forbidden');
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'board' => 'tarefas']);
    }

    public function test_single_move_applies_the_saved_status_mapping(): void
    {
        BoardFieldMapping::factory()->create(['from_board' => TaskBoard::Tasks, 'to_board' => TaskBoard::Backlog, 'field' => 'status', 'from_value' => 'Fazendo', 'to_value' => 'Novo']);
        $task = Task::factory()->create(['status' => 'Fazendo']);
        $this->actingAs($this->mover());

        $this->postJson("/api/tasks/{$task->id}/move", ['board' => 'backlog'])->assertOk()->assertJsonPath('task.status', 'Novo');
    }

    private function mover(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['move'], 'backlog' => ['create']])->create();
    }
}
