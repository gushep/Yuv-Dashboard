<?php

namespace Tests\Feature;

use App\Models\MondayConnection;
use App\Models\Task;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Com as tasks próprias como fonte (METRICS_TASKS_SOURCE=metrics), as rotas antigas dos cards do Monday usam a task
 * do Metrics e nenhuma delas chama o Monday, mesmo com o token e o quadro ainda configurados.
 */
class OwnTasksWithoutMondayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['metrics.tasks_source' => 'metrics']);
        $connection = MondayConnection::current();
        $connection->board_id = '123';
        $connection->token = 'token-secreto';
        $connection->column_map = ['Sprint' => 'sprint', 'Status' => 'status'];
        $connection->save();
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/*' => Http::response(['data' => ['items' => []]])]);
    }

    public function test_monday_card_id_resolves_to_the_own_task_without_calling_monday(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Tasks)->create(['monday_item_id' => '13697996469']);
        $this->actingAs($this->editor());

        $this->getJson('/api/items/13697996469')->assertOk()->assertExactJson(['taskId' => $task->id, 'source' => 'metrics']);
        $this->getJson("/api/items/{$task->id}")->assertOk()->assertJsonPath('taskId', $task->id);
        $this->getJson('/api/items/13697996469/activity')->assertOk()->assertExactJson(['activity' => []]);
        $this->getJson('/api/items/99999999999')->assertNotFound()->assertJsonPath('error', 'Este card do Monday não tem task correspondente no Metrics.');

        Http::assertNothingSent();
    }

    public function test_monday_card_id_of_a_task_the_user_cannot_see_is_forbidden(): void
    {
        Task::factory()->inBoard(TaskBoard::Funnel)->create(['monday_item_id' => '555']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view']])->create());

        $this->getJson('/api/items/555')->assertForbidden();
    }

    public function test_status_change_from_the_tasks_screen_updates_the_own_task_and_records_history(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Tasks)->create(['status' => 'Backlog']);
        $editor = $this->editor();

        $this->actingAs($editor)->postJson("/api/items/{$task->id}/status", ['status' => 'Em progresso'])
            ->assertOk()->assertExactJson(['saved' => true, 'status' => 'Em progresso']);

        $this->assertSame('Em progresso', $task->fresh()->status);
        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'status', 'user_id' => $editor->id]);
        Http::assertNothingSent();
    }

    public function test_status_change_without_edit_permission_on_the_board_is_refused(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Tasks)->create(['status' => 'Backlog']);
        $reader = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withBoardPermissions(['tarefas' => ['view']])->create();

        $this->actingAs($reader)->postJson("/api/items/{$task->id}/status", ['status' => 'Em progresso'])
            ->assertUnprocessable()->assertJsonValidationErrors(['item' => 'Sem permissão para editar esta task.']);

        $this->assertSame('Backlog', $task->fresh()->status);
    }

    public function test_bulk_change_updates_each_own_task_and_reports_the_ones_not_found(): void
    {
        $first = Task::factory()->inBoard(TaskBoard::Tasks)->create(['priority' => 'Baixa']);
        $imported = Task::factory()->inBoard(TaskBoard::Tasks)->create(['priority' => 'Baixa', 'monday_item_id' => '13694805091']);

        $this->actingAs($this->editor())->postJson('/api/items/bulk', ['items' => [(string) $first->id, '13694805091', '99999999999'], 'field' => 'Prioridade', 'value' => 'Alta'])
            ->assertOk()
            ->assertJsonPath('updated', [(string) $first->id, '13694805091'])
            ->assertJsonPath('failed', ['99999999999' => 'Task não encontrada no Metrics.']);

        $this->assertSame('Alta', $first->fresh()->priority);
        $this->assertSame('Alta', $imported->fresh()->priority);
        Http::assertNothingSent();
    }

    public function test_monday_card_edits_comments_and_attachments_are_refused_without_calling_monday(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Tasks)->create();
        $this->actingAs($this->editor());
        $refused = 'As tasks são do Metrics: abra a task para editar, comentar ou anexar.';

        $this->postJson("/api/items/{$task->id}/columns", ['column' => 'status', 'value' => 'Feito'])->assertUnprocessable()->assertJsonPath('error', $refused);
        $this->getJson("/api/items/{$task->id}/columns/status/options")->assertUnprocessable()->assertJsonPath('error', $refused);
        $this->postJson("/api/items/{$task->id}/comments", ['text' => 'Testado'])->assertUnprocessable()->assertJsonPath('error', $refused);
        $this->postJson("/api/items/{$task->id}/comments/10/files", [])->assertUnprocessable()->assertJsonPath('error', $refused);

        Http::assertNothingSent();
    }

    public function test_old_monday_card_link_redirects_to_the_own_task_link(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Tasks)->create(['monday_item_id' => '13697996469']);
        $this->actingAs($this->editor());

        $this->get('/tarefas?item=13697996469&sprint=21')->assertRedirect("/tarefas?sprint=21&task={$task->id}");
        $this->get('/?item=13697996469')->assertRedirect("/?task={$task->id}");
        $this->get('/tarefas?item=99999999999')->assertOk();

        Http::assertNothingSent();
    }

    public function test_old_monday_card_link_is_kept_when_monday_is_the_source(): void
    {
        config(['metrics.tasks_source' => 'monday']);
        Task::factory()->inBoard(TaskBoard::Tasks)->create(['monday_item_id' => '13697996469']);

        $this->actingAs($this->editor())->get('/tarefas?item=13697996469')->assertOk();
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
    }
}
