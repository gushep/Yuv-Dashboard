<?php

namespace Tests\Feature;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_task_records_who_created_it(): void
    {
        $ana = User::factory()->create();
        $this->actingAs($ana);

        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create();

        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'created', 'user_id' => $ana->id]);
        $this->assertSame('"funil"', $task->events()->first()->getRawOriginal('to_value'));
    }

    public function test_each_changed_field_becomes_one_history_line_with_previous_and_new_value(): void
    {
        $task = Task::factory()->create(['status' => 'Backlog', 'estimate_hours' => 8, 'production_bug' => false]);
        $this->actingAs($bruno = User::factory()->create());

        $task->update(['status' => 'Em progresso', 'estimate_hours' => 8, 'production_bug' => true, 'starts_on' => '2026-12-02']);

        $events = $task->events()->where('field', '!=', 'created')->get()->keyBy('field');
        $this->assertSame(['production_bug', 'starts_on', 'status'], $events->keys()->sort()->values()->all());
        $this->assertSame(['Backlog', 'Em progresso'], [$events['status']->from_value, $events['status']->to_value]);
        $this->assertSame([false, true], [$events['production_bug']->from_value, $events['production_bug']->to_value]);
        $this->assertSame([null, '2026-12-02'], [$events['starts_on']->from_value, $events['starts_on']->to_value]);
        $this->assertSame($bruno->id, $events['status']->user_id);
    }

    public function test_long_text_changes_are_recorded_without_copying_the_text(): void
    {
        $task = Task::factory()->create();

        $task->update(['description' => str_repeat('Texto longo. ', 200)]);

        $event = $task->events()->where('field', 'description')->first();
        $this->assertNull($event->from_value);
        $this->assertNull($event->to_value);
    }

    public function test_assignees_and_sprints_changes_are_recorded_once(): void
    {
        $task = Task::factory()->create();
        [$ana, $bruno] = User::factory()->count(2)->create();
        $sprint = Sprint::factory()->create();

        $task->syncAssignees([$ana->id, $bruno->id]);
        $task->syncAssignees([$bruno->id, $ana->id]);
        $task->syncSprints([$sprint->id]);

        $this->assertSame(1, $task->events()->where('field', 'assignees')->count());
        $this->assertEqualsCanonicalizing([$ana->id, $bruno->id], $task->events()->where('field', 'assignees')->first()->to_value);
        $this->assertSame([$sprint->id], $task->events()->where('field', 'sprints')->first()->to_value);
        $this->assertSame([$task->id], $sprint->tasks()->pluck('tasks.id')->all());
    }

    public function test_task_keeps_the_link_to_its_demand(): void
    {
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $task = Task::factory()->create(['demand_id' => $demand->id]);

        $this->assertTrue($task->demand->is($demand));
        $this->assertSame([$task->id], $demand->derived()->pluck('id')->all());
    }

    public function test_comment_mentions_only_people_that_exist(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $comment = TaskComment::factory()->create(['body' => "@[Ana](user:{$ana->id}) pode olhar? @[Fantasma](user:99999)"]);

        $comment->syncMentions();

        $this->assertSame([$ana->id], $comment->mentions()->pluck('users.id')->all());
    }

    public function test_field_options_are_the_same_global_catalog_for_every_board(): void
    {
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Backlog', 'position' => 1]);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Em progresso', 'position' => 2]);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => 'funil', 'label' => 'Antigo do Funil', 'position' => 1]);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Antigo', 'archived_at' => now()]);

        $this->assertSame(['Backlog', 'Em progresso'], array_column(TaskFieldOption::labels('status', TaskBoard::Funnel), 'label'));
        $this->assertSame(['Backlog', 'Em progresso'], array_column(TaskFieldOption::labels('status', TaskBoard::Tasks), 'label'));
    }

    public function test_attachment_bytes_stay_out_of_serialization(): void
    {
        $attachment = TaskAttachment::factory()->create();

        $this->assertArrayNotHasKey('data', $attachment->toArray());
        $this->assertSame('teste', $attachment->fresh()->data);
    }
}
