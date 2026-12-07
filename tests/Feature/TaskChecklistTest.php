<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TaskChecklistTest extends TestCase
{
    use RefreshDatabase;

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
    }

    public function test_adding_an_item_puts_it_at_the_end_and_records_it_in_the_history(): void
    {
        $task = Task::factory()->create();
        TaskChecklistItem::factory()->for($task)->create(['body' => 'Primeiro', 'position' => 1]);

        $this->actingAs($editor = $this->editor())
            ->postJson(route('tasks.checklist.store', $task), ['body' => 'Revisar PR'])
            ->assertCreated()
            ->assertJsonPath('items.1.body', 'Revisar PR')
            ->assertJsonPath('items.1.position', 2)
            ->assertJsonPath('items.1.done', false);

        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'checklist', 'user_id' => $editor->id, 'from_value' => null, 'to_value' => '"Revisar PR"']);
    }

    public function test_editing_the_text_records_the_previous_and_new_text(): void
    {
        $item = TaskChecklistItem::factory()->create(['body' => 'Antes']);

        $this->actingAs($this->editor())
            ->patchJson(route('tasks.checklist.update', [$item->task_id, $item]), ['body' => 'Depois'])
            ->assertOk()
            ->assertJsonPath('items.0.body', 'Depois');

        $event = $item->task->events()->where('field', 'checklist')->sole();
        $this->assertSame(['Antes', 'Depois'], [$event->from_value, $event->to_value]);
    }

    public function test_checking_an_item_records_who_and_when_and_unchecking_clears_them(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $item = TaskChecklistItem::factory()->create(['body' => 'Subir build']);
        $editor = $this->editor();

        $this->actingAs($editor)
            ->postJson(route('tasks.checklist.toggle', [$item->task_id, $item]), ['done' => true])
            ->assertOk()
            ->assertJsonPath('items.0.done', true)
            ->assertJsonPath('items.0.doneBy', ['id' => $editor->id, 'name' => $editor->name])
            ->assertJsonPath('items.0.doneAt', now()->toIso8601String());

        $this->assertDatabaseHas('task_checklist_items', ['id' => $item->id, 'done' => true, 'done_by' => $editor->id, 'done_at' => '2026-12-02 10:00:00']);
        $event = $item->task->events()->where('field', 'checklist')->sole();
        $this->assertSame(['[ ] Subir build', '[x] Subir build'], [$event->from_value, $event->to_value]);

        $this->postJson(route('tasks.checklist.toggle', [$item->task_id, $item]), ['done' => false])->assertOk();

        $this->assertDatabaseHas('task_checklist_items', ['id' => $item->id, 'done' => false, 'done_by' => null, 'done_at' => null]);
        $this->assertSame(2, $item->task->events()->where('field', 'checklist')->count());
    }

    public function test_reordering_saves_the_new_order(): void
    {
        $task = Task::factory()->create();
        [$first, $second, $third] = collect([1, 2, 3])->map(fn (int $position) => TaskChecklistItem::factory()->for($task)->create(['position' => $position]))->all();

        $this->actingAs($this->editor())
            ->postJson(route('tasks.checklist.reorder', $task), ['ids' => [$third->id, $first->id, $second->id]])
            ->assertOk();

        $this->assertSame([$third->id, $first->id, $second->id], $task->checklistItems()->pluck('id')->all());
        $this->assertSame(1, $task->events()->where('field', 'checklist')->count());
    }

    public function test_reordering_requires_exactly_the_task_items(): void
    {
        $task = Task::factory()->create();
        $mine = TaskChecklistItem::factory()->for($task)->create();
        $other = TaskChecklistItem::factory()->create();

        $this->actingAs($this->editor())
            ->postJson(route('tasks.checklist.reorder', $task), ['ids' => [$mine->id, $other->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');
    }

    public function test_deleting_an_item_records_its_text_in_the_history(): void
    {
        $item = TaskChecklistItem::factory()->create(['body' => 'Apagar']);

        $this->actingAs($this->editor())
            ->deleteJson(route('tasks.checklist.destroy', [$item->task_id, $item]))
            ->assertOk()
            ->assertJsonPath('items', []);

        $this->assertModelMissing($item);
        $event = $item->task->events()->where('field', 'checklist')->sole();
        $this->assertSame(['Apagar', null], [$event->from_value, $event->to_value]);
    }

    public function test_an_item_of_another_task_is_not_found(): void
    {
        $task = Task::factory()->create();
        $item = TaskChecklistItem::factory()->create();

        $this->actingAs($this->editor())
            ->postJson(route('tasks.checklist.toggle', [$task, $item]), ['done' => true])
            ->assertNotFound();
    }

    public function test_reading_needs_only_the_screen_but_changing_needs_permission_to_update_cards(): void
    {
        $item = TaskChecklistItem::factory()->create(['body' => 'Ler']);
        $reader = User::factory()->withScreens(Screen::RawData)->create();

        $this->actingAs($reader)->getJson(route('tasks.checklist.index', $item->task_id))->assertOk()->assertJsonPath('items.0.body', 'Ler');
        $this->postJson(route('tasks.checklist.store', $item->task_id), ['body' => 'Novo'])->assertForbidden();
        $this->postJson(route('tasks.checklist.toggle', [$item->task_id, $item]), ['done' => true])->assertForbidden();
        $this->deleteJson(route('tasks.checklist.destroy', [$item->task_id, $item]))->assertForbidden();

        $this->assertDatabaseCount('task_checklist_items', 1);
        $this->assertFalse($item->fresh()->done);
    }

    public function test_people_without_the_tasks_screen_cannot_read_the_checklist(): void
    {
        $item = TaskChecklistItem::factory()->create();

        $this->actingAs(User::factory()->withScreens(Screen::Capacity)->create())
            ->getJson(route('tasks.checklist.index', $item->task_id))
            ->assertForbidden();
    }
}
