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

    public function test_listing_filters_boards_before_counting_and_paginating(): void
    {
        $visible = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        Task::factory()->count(3)->create();
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withBoardPermissions(['funil' => ['view']])->create();

        $this->actingAs($user)->getJson('/api/tasks?per_page=1')
            ->assertOk()->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', $visible->id)
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('pagination.lastPage', 1);
        $this->getJson('/api/tasks?board=tarefas')->assertForbidden();
    }

    public function test_no_board_access_forbids_listing_even_with_update_items_permission(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withBoardPermissions([])->create();

        $this->actingAs($user)->getJson('/api/tasks')->assertForbidden();
    }

    public function test_hidden_board_cannot_be_read_through_task_details_comments_attachments_or_checklist(): void
    {
        $task = Task::factory()->create();
        $attachment = TaskAttachment::factory()->for($task)->create();
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withBoardPermissions(['funil' => ['view']])->create();
        $this->actingAs($user);

        $this->getJson("/api/tasks/{$task->id}")->assertForbidden();
        $this->getJson("/api/tasks/{$task->id}/comments")->assertForbidden();
        $this->getJson("/api/tasks/{$task->id}/attachments")->assertForbidden();
        $this->getJson("/api/task-attachments/{$attachment->id}")->assertForbidden();
        $this->getJson("/api/tasks/{$task->id}/checklist")->assertForbidden();
    }

    public function test_related_demands_and_derived_task_names_are_hidden_without_board_access(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['name' => 'Demanda reservada']);
        $task = Task::factory()->create(['demand_id' => $demand->id]);
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view']])->create();

        $this->actingAs($user)->getJson("/api/tasks/{$task->id}")
            ->assertOk()->assertJsonPath('task.demand', null)->assertDontSee('Demanda reservada');

        $user->update(['board_permissions' => ['funil' => ['view']]]);
        $this->getJson("/api/tasks/{$demand->id}")->assertOk()->assertJsonCount(0, 'task.derived');
    }

    public function test_create_and_edit_can_be_granted_without_global_update_items_permission(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)
            ->withBoardPermissions(['funil' => ['create', 'edit']])->create();
        $this->actingAs($user);

        $response = $this->postJson('/api/tasks', ['board' => 'funil', 'name' => 'Nova demanda'])->assertCreated();
        $id = $response->json('task.id');
        $this->patchJson("/api/tasks/{$id}", ['name' => 'Demanda revisada'])->assertOk();
        $this->assertDatabaseHas('tasks', ['id' => $id, 'name' => 'Demanda revisada']);
        $this->postJson('/api/tasks', ['board' => 'tarefas', 'name' => 'Sem acesso'])->assertForbidden();
        $this->assertDatabaseCount('tasks', 1);
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function restrictedWrites(): array
    {
        return [
            'editar' => ['PATCH', '', ['name' => 'Alterada']],
            'excluir' => ['DELETE', '', []],
            'mover' => ['POST', '/move', ['board' => 'funil']],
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
            ->withBoardPermissions(['tarefas' => ['view']])->create();
        $eventCount = $task->events()->count();

        $this->actingAs($user)->json($method, "/api/tasks/{$task->id}{$suffix}", $payload)->assertForbidden();

        $this->assertDatabaseCount('tasks', 1);
        $this->assertSame('Original', $task->fresh()->name);
        $this->assertSame($eventCount, $task->events()->count());
    }

    public function test_moving_requires_create_on_the_destination_and_edit_cannot_bypass_it(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions([
            'funil' => ['edit', 'move'], 'backlog' => ['view'],
        ])->create();
        $this->actingAs($user);

        $this->postJson("/api/tasks/{$task->id}/move", ['board' => 'backlog'])->assertForbidden();
        $this->patchJson("/api/tasks/{$task->id}", ['board' => 'backlog'])->assertForbidden();
        $this->assertSame(TaskBoard::Funnel, $task->fresh()->board);

        $user->update(['board_permissions' => ['funil' => ['move'], 'backlog' => ['create']]]);
        $this->postJson("/api/tasks/{$task->id}/move", ['board' => 'backlog'])->assertOk();
        $this->assertSame(TaskBoard::Backlog, $task->fresh()->board);
    }

    public function test_reordering_requires_move_and_cannot_be_bypassed_by_patch(): void
    {
        $task = Task::factory()->create(['position' => 4]);
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withBoardPermissions(['tarefas' => ['edit']])->create();
        $this->actingAs($user);

        $this->postJson('/api/tasks/reorder', ['board' => 'tarefas', 'ids' => [$task->id]])->assertForbidden();
        $this->patchJson("/api/tasks/{$task->id}", ['position' => 0])->assertForbidden();
        $this->assertSame(4, $task->fresh()->position);

        $user->update(['board_permissions' => ['tarefas' => ['move']]]);
        $this->postJson('/api/tasks/reorder', ['board' => 'tarefas', 'ids' => [$task->id]])->assertOk();
        $this->assertSame(0, $task->fresh()->position);
    }

    public function test_generating_requires_reading_the_demand_and_creating_in_tasks(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withBoardPermissions(['funil' => ['view']])->create();
        $this->actingAs($user)->postJson("/api/tasks/{$demand->id}/generate")->assertForbidden();
        $this->assertDatabaseCount('tasks', 1);

        $user->update(['board_permissions' => ['funil' => ['view'], 'tarefas' => ['create']]]);
        $this->postJson("/api/tasks/{$demand->id}/generate")->assertCreated();
        $this->assertDatabaseHas('tasks', ['demand_id' => $demand->id, 'board' => 'tarefas']);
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

    public function test_revoking_board_access_blocks_existing_authors_from_changing_comments_and_attachments(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withBoardPermissions([])->create();
        $comment = TaskComment::factory()->create(['user_id' => $user->id]);
        $attachment = TaskAttachment::factory()->create(['task_id' => $comment->task_id, 'user_id' => $user->id]);
        $this->actingAs($user);

        $this->patchJson("/api/task-comments/{$comment->id}", ['body' => 'Alterado'])->assertForbidden();
        $this->deleteJson("/api/task-comments/{$comment->id}")->assertForbidden();
        $this->deleteJson("/api/task-attachments/{$attachment->id}")->assertForbidden();
        $this->assertModelExists($comment);
        $this->assertModelExists($attachment);
    }

    public function test_board_editor_can_update_checklist_without_global_update_items_permission(): void
    {
        $item = TaskChecklistItem::factory()->create();
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['edit']])->create();

        $this->actingAs($user)->postJson("/api/tasks/{$item->task_id}/checklist/{$item->id}/toggle", ['done' => true])->assertOk();

        $this->assertDatabaseHas('task_checklist_items', ['id' => $item->id, 'done' => true, 'done_by' => $user->id]);
    }
}
