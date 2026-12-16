<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskChecklistItem;
use App\Models\TaskComment;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TaskEndpointPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_listing_counts_the_tasks_of_every_board_for_who_can_view_tasks(): void
    {
        Task::factory()->inBoard(TaskBoard::Funnel)->create();
        Task::factory()->count(3)->create();
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withTaskPermissions(['view'])->create();

        $this->actingAs($user)->getJson('/api/tasks?per_page=1')
            ->assertOk()->assertJsonCount(1, 'tasks')
            ->assertJsonPath('pagination.total', 4)->assertJsonPath('pagination.lastPage', 4);
        $this->getJson('/api/tasks?board=tarefas')->assertOk()->assertJsonCount(3, 'tasks');
    }

    public function test_no_task_access_forbids_listing_even_with_update_items_permission(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withTaskPermissions([])->create();

        $this->actingAs($user)->getJson('/api/tasks')->assertForbidden();
    }

    public function test_without_view_permission_task_details_comments_attachments_and_checklist_are_forbidden(): void
    {
        $task = Task::factory()->create();
        $attachment = TaskAttachment::factory()->for($task)->create();
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withTaskPermissions([])->create();
        $this->actingAs($user);

        $this->getJson("/api/tasks/{$task->id}")->assertForbidden();
        $this->getJson("/api/tasks/{$task->id}/comments")->assertForbidden();
        $this->getJson("/api/tasks/{$task->id}/attachments")->assertForbidden();
        $this->getJson("/api/task-attachments/{$attachment->id}")->assertForbidden();
        $this->getJson("/api/tasks/{$task->id}/checklist")->assertForbidden();
    }

    public function test_related_demands_and_derived_tasks_are_shown_to_who_can_view_tasks(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Demanda reservada']);
        $task = Task::factory()->create(['demand_id' => $demand->id]);
        $user = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create();

        $this->actingAs($user)->getJson("/api/tasks/{$task->id}")
            ->assertOk()->assertJsonPath('task.demand.name', 'Demanda reservada');
        $this->getJson("/api/tasks/{$demand->id}")->assertOk()->assertJsonCount(1, 'task.derived');
    }

    public function test_create_and_edit_can_be_granted_without_global_update_items_permission(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)
            ->withTaskPermissions(['view', 'create', 'edit'])->create();
        $this->actingAs($user);

        $response = $this->postJson('/api/tasks', ['board' => 'funil', 'name' => 'Nova demanda'])->assertCreated();
        $id = $response->json('task.id');
        $this->patchJson("/api/tasks/{$id}", ['name' => 'Demanda revisada'])->assertOk();
        $this->assertDatabaseHas('tasks', ['id' => $id, 'name' => 'Demanda revisada']);
        $this->postJson('/api/tasks', ['board' => 'tarefas', 'name' => 'Também cria em Tarefas'])->assertCreated();
        $this->assertDatabaseCount('tasks', 2);
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function restrictedWrites(): array
    {
        return [
            'editar' => ['PATCH', '', ['name' => 'Alterada']],
            'excluir' => ['DELETE', '', []],
            'duplicar' => ['POST', '/duplicate', []],
            'arquivar' => ['POST', '/archive', []],
            'desarquivar' => ['POST', '/unarchive', []],
            'restaurar' => ['POST', '/restore', []],
            'comentar' => ['POST', '/comments', ['body' => 'Comentário']],
            'checklist' => ['POST', '/checklist', ['body' => 'Verificar']],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('restrictedWrites')]
    public function test_view_only_permission_refuses_real_write_routes_even_with_global_update_permission(string $method, string $suffix, array $payload): void
    {
        $task = Task::factory()->create(['name' => 'Original']);
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withTaskPermissions(['view'])->create();
        $eventCount = $task->events()->count();

        $this->actingAs($user)->json($method, "/api/tasks/{$task->id}{$suffix}", $payload)->assertForbidden();

        $this->assertDatabaseCount('tasks', 1);
        $this->assertSame('Original', $task->fresh()->name);
        $this->assertSame($eventCount, $task->events()->count());
    }

    public function test_reordering_requires_move_and_cannot_be_bypassed_by_patch(): void
    {
        $task = Task::factory()->create(['position' => 4]);
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withTaskPermissions(['view', 'edit'])->create();
        $this->actingAs($user);

        $this->postJson('/api/tasks/reorder', ['board' => 'tarefas', 'ids' => [$task->id]])->assertForbidden();
        $this->patchJson("/api/tasks/{$task->id}", ['position' => 0])->assertForbidden();
        $this->assertSame(4, $task->fresh()->position);

        $user->update(['task_permissions' => ['view', 'move']]);
        $this->postJson('/api/tasks/reorder', ['board' => 'tarefas', 'ids' => [$task->id]])->assertOk();
        $this->assertSame(0, $task->fresh()->position);
    }

    public function test_generating_requires_reading_the_demand_and_creating_in_tasks(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withTaskPermissions(['view'])->create();
        $this->actingAs($user)->postJson("/api/tasks/{$demand->id}/generate")->assertForbidden();
        $this->assertDatabaseCount('tasks', 1);

        $user->update(['task_permissions' => ['view', 'create']]);
        $this->postJson("/api/tasks/{$demand->id}/generate")->assertOk();
        $this->assertDatabaseHas('tasks', ['id' => $demand->id, 'board' => 'tarefas']);
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_comment_only_user_can_comment_edit_own_comment_and_attach_without_editing_the_task(): void
    {
        Notification::fake();
        $task = Task::factory()->create();
        $user = User::factory()->withScreens(Screen::RawData)->create();
        $this->actingAs($user);

        $response = $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'Verificado'])->assertCreated();
        $id = $response->json('comment.id');
        $this->patchJson("/api/task-comments/{$id}", ['body' => 'Revisado'])->assertOk()->assertJsonPath('comment.canEdit', true);
        $this->post("/api/tasks/{$task->id}/attachments", [
            'task_comment_id' => $id, 'file' => UploadedFile::fake()->createWithContent('evidencia.txt', 'OK'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->patchJson("/api/tasks/{$task->id}", ['name' => 'Outra'])->assertForbidden();
        $this->assertDatabaseHas('task_comments', ['id' => $id, 'body' => 'Revisado']);
        $this->assertDatabaseHas('task_attachments', ['task_id' => $task->id, 'task_comment_id' => $id]);
        $this->assertSame('OK', Storage::disk('attachments')->get(TaskAttachment::query()->where('task_comment_id', $id)->sole()->path));
        Notification::assertNothingSent();
    }

    public function test_revoking_task_access_blocks_existing_authors_from_changing_comments_and_attachments(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withTaskPermissions([])->create();
        $comment = TaskComment::factory()->create(['user_id' => $user->id]);
        $attachment = TaskAttachment::factory()->create(['task_id' => $comment->task_id, 'user_id' => $user->id]);
        $this->actingAs($user);

        $this->patchJson("/api/task-comments/{$comment->id}", ['body' => 'Alterado'])->assertForbidden();
        $this->deleteJson("/api/task-comments/{$comment->id}")->assertForbidden();
        $this->deleteJson("/api/task-attachments/{$attachment->id}")->assertForbidden();
        $this->assertModelExists($comment);
        $this->assertModelExists($attachment);
    }

    public function test_task_editor_can_update_checklist_without_global_update_items_permission(): void
    {
        $item = TaskChecklistItem::factory()->create();
        $user = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'edit'])->create();

        $this->actingAs($user)->postJson("/api/tasks/{$item->task_id}/checklist/{$item->id}/toggle", ['done' => true])->assertOk();

        $this->assertDatabaseHas('task_checklist_items', ['id' => $item->id, 'done' => true, 'done_by' => $user->id]);
    }
}
