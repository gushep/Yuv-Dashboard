<?php

namespace Tests\Feature;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskBulkUpdateApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_changes_the_field_on_editable_tasks_records_history_and_skips_the_rest(): void
    {
        $user = User::factory()->withTaskPermissions(['view', 'edit'])->create();
        [$first, $second] = Task::factory()->count(2)->create(['status' => 'Backlog']);
        $untouched = Task::factory()->create(['status' => 'Nova']);

        $response = $this->actingAs($user)->postJson('/api/tasks/bulk-update', [
            'ids' => [$first->id, $second->id, 999999], 'field' => 'status', 'value' => 'Fazendo',
        ])->assertOk()
            ->assertJsonPath('summary', ['updated' => 2, 'skipped' => 1])
            ->assertJsonPath('updated.0.status', 'Fazendo');
        $this->assertSame(['Task não encontrada.'], $response->json('skipped.*.message'));

        $this->actingAs(User::factory()->withTaskPermissions(['view'])->create())->postJson('/api/tasks/bulk-update', [
            'ids' => [$untouched->id], 'field' => 'status', 'value' => 'Fazendo',
        ])->assertOk()->assertJsonPath('skipped.0.message', 'Você não tem permissão para editar esta task.');

        $this->assertSame(['Fazendo', 'Fazendo', 'Nova'], [$first->fresh()->status, $second->fresh()->status, $untouched->fresh()->status]);
        $this->assertDatabaseHas('task_events', ['task_id' => $first->id, 'field' => 'status', 'user_id' => $user->id]);
        $this->assertDatabaseMissing('task_events', ['task_id' => $untouched->id, 'field' => 'status']);
    }

    public function test_task_the_user_cannot_view_gets_the_missing_task_answer_without_its_name(): void
    {
        $user = User::factory()->withTaskPermissions([])->create();
        $hidden = Task::factory()->create(['board' => TaskBoard::Funnel, 'name' => 'Demanda sigilosa', 'status' => 'Nova']);

        $response = $this->actingAs($user)->postJson('/api/tasks/bulk-update', [
            'ids' => [$hidden->id, 999999], 'field' => 'status', 'value' => 'Fazendo',
        ])->assertOk()->assertJsonPath('summary', ['updated' => 0, 'skipped' => 2]);

        $this->assertSame([
            ['id' => $hidden->id, 'name' => null, 'message' => 'Task não encontrada.'],
            ['id' => 999999, 'name' => null, 'message' => 'Task não encontrada.'],
        ], $response->json('skipped'));
        $response->assertDontSee('Demanda sigilosa');
        $this->assertSame('Nova', $hidden->fresh()->status);
    }

    public function test_people_are_replaced_added_or_removed_and_clearing_a_checkbox_unchecks_it(): void
    {
        $this->actingAs(User::factory()->canUpdateItems()->create());
        [$ana, $bia] = User::factory()->count(2)->create();
        $task = Task::factory()->create(['production_bug' => true]);
        $task->syncAssignees([$ana->id]);

        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'assignees', 'value' => [$bia->id], 'mode' => 'add'])->assertOk();
        $this->assertEqualsCanonicalizing([$ana->id, $bia->id], $task->assignees()->pluck('users.id')->all());
        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'assignees', 'value' => [$ana->id], 'mode' => 'remove'])->assertOk();
        $this->assertSame([$bia->id], $task->assignees()->pluck('users.id')->all());
        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'assignees', 'value' => null])->assertOk();
        $this->assertSame([], $task->assignees()->pluck('users.id')->all());

        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'productionBug', 'value' => null])
            ->assertOk()->assertJsonPath('summary.updated', 1);
        $this->assertFalse($task->fresh()->production_bug);
    }

    public function test_custom_columns_are_global_and_follow_the_column_rules_in_tasks_of_every_board(): void
    {
        $this->actingAs(User::factory()->canUpdateItems()->create());
        BoardColumn::factory()->withOptions(BoardColumnType::Tags, ['Front', 'Back'])->create(['key' => 'areas', 'label' => 'Áreas']);
        BoardColumn::factory()->withOptions(BoardColumnType::Status, ['Cliente', 'Interno'])->create(['key' => 'origem', 'label' => 'Origem']);
        $task = Task::factory()->create();
        $demand = Task::factory()->create(['board' => TaskBoard::Funnel]);

        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'custom:areas', 'value' => ['Front']])->assertOk();
        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'custom:areas', 'value' => ['Back'], 'mode' => 'add'])
            ->assertOk()->assertJsonPath('updated.0.custom.areas', ['Front', 'Back']);
        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id, $demand->id], 'field' => 'custom:origem', 'value' => 'Parceiro'])
            ->assertOk()->assertJsonPath('summary', ['updated' => 0, 'skipped' => 2]);
        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id, $demand->id], 'field' => 'custom:origem', 'value' => 'Cliente'])
            ->assertOk()->assertJsonPath('summary', ['updated' => 2, 'skipped' => 0]);
        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'custom:origem']);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'custom:origem']);
    }

    public function test_replacing_a_filled_timeline_keeps_the_from_and_to_dates(): void
    {
        $this->actingAs(User::factory()->canUpdateItems()->create());
        BoardColumn::factory()->create(['key' => 'periodo', 'label' => 'Período', 'type' => BoardColumnType::Timeline]);
        $task = Task::factory()->create();
        $this->patchJson("/api/tasks/{$task->id}", ['custom' => ['periodo' => ['from' => '2026-12-01', 'to' => '2026-12-05']]])->assertOk();

        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'custom:periodo', 'value' => ['from' => '2026-12-07', 'to' => '2026-12-11']])
            ->assertOk()
            ->assertJsonPath('summary', ['updated' => 1, 'skipped' => 0])
            ->assertJsonPath('updated.0.custom.periodo', ['from' => '2026-12-07', 'to' => '2026-12-11']);
    }

    public function test_name_and_unknown_fields_are_rejected(): void
    {
        $this->actingAs(User::factory()->canUpdateItems()->create());
        $task = Task::factory()->create();

        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'name', 'value' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('field');
        $this->postJson('/api/tasks/bulk-update', ['ids' => [$task->id], 'field' => 'senha', 'value' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('field');
    }
}
