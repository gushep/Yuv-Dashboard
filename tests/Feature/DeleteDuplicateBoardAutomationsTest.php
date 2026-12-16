<?php

namespace Tests\Feature;

use App\Models\BoardAutomation;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteDuplicateBoardAutomationsTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_15_194254_delete_duplicate_board_automations.php'))->up();
    }

    public function test_copies_of_the_same_rule_are_deleted_keeping_the_enabled_one(): void
    {
        BoardAutomation::query()->delete();
        $trigger = ['type' => 'status_changed', 'to' => ['Em progresso'], 'on_create' => true];
        $copies = collect([TaskBoard::Funnel, TaskBoard::Backlog, TaskBoard::Tasks])
            ->map(fn (TaskBoard $board): BoardAutomation => BoardAutomation::factory()->inBoard($board)->triggeredBy($trigger)->create(['enabled' => false]));
        $copies[1]->update(['enabled' => true]);
        $other = BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->triggeredBy(['type' => 'status_changed', 'to' => ['Implementado'], 'on_create' => false])->create();

        $this->migrate();
        $this->migrate();

        $this->assertSame([$copies[1]->id, $other->id], BoardAutomation::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_disabled_copies_keep_the_tarefas_rule_and_task_created_rules_of_different_stages_stay(): void
    {
        BoardAutomation::query()->delete();
        $trigger = ['type' => 'status_changed', 'to' => ['Implementado'], 'on_create' => false];
        $funnel = BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->triggeredBy($trigger)->create(['enabled' => false]);
        $tasks = BoardAutomation::factory()->inBoard(TaskBoard::Tasks)->triggeredBy($trigger)->create(['enabled' => false]);
        $created = ['type' => 'task_created'];
        $newDemand = BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->triggeredBy($created)->create();
        $newTask = BoardAutomation::factory()->inBoard(TaskBoard::Tasks)->triggeredBy($created)->create();

        $this->migrate();

        $this->assertModelMissing($funnel);
        $this->assertModelExists($tasks);
        $this->assertModelExists($newDemand);
        $this->assertModelExists($newTask);
    }
}
