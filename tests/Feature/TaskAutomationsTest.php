<?php

namespace Tests\Feature;

use App\Models\Task;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TaskAutomationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 15:00:00');
    }

    public function test_new_funnel_task_without_status_starts_as_new(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => null]);

        $this->assertSame('Novo', $task->fresh()->status);
        $event = $task->events()->where('field', 'status')->sole();
        $this->assertSame([null, 'Novo', 'automation'], [$event->from_value, $event->to_value, $event->source]);
    }

    public function test_new_task_outside_the_funnel_keeps_an_empty_status(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => null]);

        $this->assertNull($task->fresh()->status);
    }

    public function test_entering_in_progress_fills_an_empty_start_date_once(): void
    {
        $task = Task::factory()->create(['status' => 'Backlog']);

        $task->update(['status' => 'Em progresso']);

        $this->assertSame('2026-12-02', $task->fresh()->starts_on->toDateString());
        $events = $task->events()->whereIn('field', ['status', 'starts_on'])->get()->keyBy('field');
        $this->assertCount(2, $events);
        $this->assertSame(['2026-12-02', 'automation'], [$events['starts_on']->to_value, $events['starts_on']->source]);
        $this->assertSame('metrics', $events['status']->source);
    }

    public function test_entering_in_progress_keeps_a_start_date_already_filled(): void
    {
        $task = Task::factory()->create(['status' => 'Backlog', 'starts_on' => '2026-11-20']);

        $task->update(['status' => 'Em progresso']);

        $this->assertSame('2026-11-20', $task->fresh()->starts_on->toDateString());
        $this->assertSame(0, $task->events()->where('field', 'starts_on')->count());
    }

    public function test_entering_done_fills_the_completion_date_and_leaving_done_keeps_it(): void
    {
        $task = Task::factory()->create(['status' => 'QA - Aprovado', 'starts_on' => '2026-11-20']);

        $task->update(['status' => 'Implementado']);
        $task->update(['status' => 'QA - Reprovado']);

        $this->assertSame('2026-12-02', $task->fresh()->completed_on->toDateString());
        $this->assertSame(1, $task->events()->where('field', 'completed_on')->where('source', 'automation')->count());
    }

    public function test_changing_other_fields_does_not_trigger_the_date_automations(): void
    {
        $task = Task::factory()->createQuietly(['status' => 'Em progresso', 'starts_on' => null]);

        $task->update(['name' => 'Outro nome']);

        $this->assertNull($task->fresh()->starts_on);
    }
}
