<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskTimeEntry;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TaskTimeTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
    }

    public function test_starting_the_timer_opens_a_running_entry_shown_on_the_task(): void
    {
        $task = Task::factory()->create();

        $this->actingAs($editor = $this->editor())
            ->postJson(route('tasks.time.start', $task))
            ->assertOk()
            ->assertJsonPath('runningSince', now()->toIso8601String())
            ->assertJsonPath('entries.0.running', true)
            ->assertJsonPath('entries.0.mine', true)
            ->assertJsonPath('task.timeTracking.runningSince', now()->toIso8601String());

        $this->assertDatabaseHas('task_time_entries', ['task_id' => $task->id, 'user_id' => $editor->id, 'stopped_at' => null]);
    }

    public function test_starting_twice_on_the_same_task_keeps_a_single_timer(): void
    {
        $task = Task::factory()->create();
        $editor = $this->editor();

        $this->actingAs($editor)->postJson(route('tasks.time.start', $task))->assertOk();
        $this->postJson(route('tasks.time.start', $task))->assertOk();

        $this->assertSame(1, TaskTimeEntry::query()->count());
    }

    public function test_stopping_adds_the_elapsed_time_to_real_hours_and_records_it_in_the_history(): void
    {
        $task = Task::factory()->create(['real_hours' => 2]);
        $editor = $this->editor();
        $this->actingAs($editor)->postJson(route('tasks.time.start', $task))->assertOk();
        Carbon::setTestNow(now()->addMinutes(90));

        $this->postJson(route('tasks.time.stop', $task))
            ->assertOk()
            ->assertJsonPath('runningSince', null)
            ->assertJsonPath('totalSeconds', 5400)
            ->assertJsonPath('task.realHours', 3.5)
            ->assertJsonPath('task.timeTracking.seconds', 5400);

        $this->assertDatabaseHas('task_time_entries', ['task_id' => $task->id, 'seconds' => 5400, 'stopped_at' => now()->toDateTimeString()]);
        $event = $task->events()->where('field', 'real_hours')->sole();
        $this->assertSame([2.0, 3.5, $editor->id, 'metrics'], [(float) $event->from_value, (float) $event->to_value, $event->user_id, $event->source]);
    }

    public function test_stopping_without_a_running_timer_is_refused(): void
    {
        $task = Task::factory()->create();
        TaskTimeEntry::factory()->for($task)->running()->create();

        $this->actingAs($this->editor())
            ->postJson(route('tasks.time.stop', $task))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['timer' => 'Você não tem cronômetro rodando nesta task.']);
    }

    public function test_starting_on_another_task_stops_the_previous_timer_and_adds_its_time(): void
    {
        $editor = $this->editor();
        $previous = Task::factory()->create(['real_hours' => null]);
        TaskTimeEntry::factory()->for($previous)->for($editor)->running(30)->create();
        $next = Task::factory()->create();

        $this->actingAs($editor)->postJson(route('tasks.time.start', $next))
            ->assertOk()
            ->assertJsonPath('stoppedTasks.0.id', $previous->id)
            ->assertJsonPath('stoppedTasks.0.realHours', 0.5);

        $this->assertSame(1, TaskTimeEntry::query()->running()->where('user_id', $editor->id)->count());
        $this->assertDatabaseHas('task_time_entries', ['task_id' => $next->id, 'user_id' => $editor->id, 'stopped_at' => null]);
        $this->assertDatabaseHas('task_time_entries', ['task_id' => $previous->id, 'seconds' => 1800]);
        $this->assertSame('0.50', $previous->refresh()->real_hours);
    }

    public function test_timers_of_other_people_keep_running(): void
    {
        $task = Task::factory()->create();
        $other = TaskTimeEntry::factory()->for($task)->running()->create();

        $this->actingAs($this->editor())->postJson(route('tasks.time.start', $task))->assertOk();

        $this->assertNull($other->refresh()->stopped_at);
    }

    public function test_manual_entry_adds_the_duration_on_the_given_day(): void
    {
        $task = Task::factory()->create(['real_hours' => 1]);

        $this->actingAs($editor = $this->editor())
            ->postJson(route('tasks.time.store', $task), ['minutes' => 45, 'date' => '2026-12-01', 'note' => 'Revisão'])
            ->assertCreated()
            ->assertJsonPath('entries.0.seconds', 2700)
            ->assertJsonPath('entries.0.note', 'Revisão')
            ->assertJsonPath('task.realHours', 1.75);

        $this->assertDatabaseHas('task_time_entries', ['task_id' => $task->id, 'user_id' => $editor->id, 'started_at' => '2026-12-01 12:00:00', 'seconds' => 2700]);
    }

    public function test_manual_entry_validates_duration_and_date(): void
    {
        $task = Task::factory()->create();

        $this->actingAs($this->editor())
            ->postJson(route('tasks.time.store', $task), ['minutes' => 0, 'date' => '2026-12-04'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['minutes' => 'A duração deve ser de pelo menos 1 minuto.', 'date' => 'A data não pode ser no futuro.']);

        $this->postJson(route('tasks.time.store', $task), ['minutes' => 1441, 'date' => '2026-12-03'])
            ->assertJsonValidationErrors(['minutes' => 'A duração deve ser de no máximo 24 horas por lançamento.']);

        $this->assertSame(0, TaskTimeEntry::query()->count());
    }

    public function test_deleting_an_own_entry_takes_its_hours_out_of_real_hours(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create(['real_hours' => 3]);
        $entry = TaskTimeEntry::factory()->for($task)->for($editor)->create(['seconds' => 3600]);

        $this->actingAs($editor)
            ->deleteJson(route('tasks.time.destroy', [$task, $entry]))
            ->assertOk()
            ->assertJsonPath('task.realHours', 2);

        $this->assertModelMissing($entry);
    }

    public function test_entries_of_other_people_cannot_be_deleted(): void
    {
        $task = Task::factory()->create(['real_hours' => 3]);
        $entry = TaskTimeEntry::factory()->for($task)->create();

        $this->actingAs($this->editor())
            ->deleteJson(route('tasks.time.destroy', [$task, $entry]))
            ->assertForbidden();

        $this->assertModelExists($entry);
    }

    public function test_an_entry_is_only_reachable_through_its_own_task(): void
    {
        $editor = $this->editor();
        $entry = TaskTimeEntry::factory()->for($editor)->create();

        $this->actingAs($editor)
            ->deleteJson(route('tasks.time.destroy', [Task::factory()->create(), $entry]))
            ->assertNotFound();
    }

    public function test_people_who_cannot_edit_the_task_only_see_the_entries(): void
    {
        $task = Task::factory()->create();
        TaskTimeEntry::factory()->for($task)->create(['seconds' => 600]);
        $reader = User::factory()->withScreens(Screen::RawData)->create();

        $this->actingAs($reader)
            ->getJson(route('tasks.time.index', $task))
            ->assertOk()
            ->assertJsonPath('totalSeconds', 600)
            ->assertJsonPath('entries.0.mine', false);
        $this->postJson(route('tasks.time.start', $task))->assertForbidden();
        $this->postJson(route('tasks.time.store', $task), ['minutes' => 10, 'date' => '2026-12-03'])->assertForbidden();

        $this->assertSame(1, TaskTimeEntry::query()->count());
    }

    public function test_task_list_shows_the_tracked_total_and_only_my_running_timer(): void
    {
        $editor = $this->editor();
        $task = Task::factory()->create();
        TaskTimeEntry::factory()->for($task)->create(['seconds' => 1200]);
        TaskTimeEntry::factory()->for($task)->running()->create();

        $this->actingAs($editor)
            ->getJson(route('tasks.index', ['board' => $task->board->value]))
            ->assertOk()
            ->assertJsonPath('tasks.0.timeTracking', ['seconds' => 1200, 'runningSince' => null]);
    }
}
