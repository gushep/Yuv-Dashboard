<?php

namespace Tests\Feature;

use App\Models\Sprint;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FillUnplannedForTasksWithSprintTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_tasks_with_a_sprint_and_an_empty_planned_field_become_unplanned_with_history(): void
    {
        $sprint = Sprint::factory()->create();
        $empty = Task::factory()->create(['planned' => null]);
        $planned = Task::factory()->create(['planned' => 'Planejada']);
        $withoutSprint = Task::factory()->create(['planned' => null]);
        $empty->sprints()->attach($sprint);
        $planned->sprints()->attach($sprint);

        (require database_path('migrations/2026_12_14_191314_fill_unplanned_for_tasks_with_sprint.php'))->up();

        $this->assertSame(['Não Planejado', 'Planejada', null], [$empty->refresh()->planned, $planned->refresh()->planned, $withoutSprint->refresh()->planned]);
        $this->assertDatabaseHas('task_events', ['task_id' => $empty->id, 'field' => 'planned', 'to_value' => json_encode('Não Planejado', JSON_UNESCAPED_UNICODE)]);
        $this->assertDatabaseMissing('task_events', ['task_id' => $planned->id, 'field' => 'planned']);
    }
}
