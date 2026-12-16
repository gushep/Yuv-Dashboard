<?php

namespace Tests\Feature;

use App\Models\BoardAutomation;
use App\Models\Task;
use App\Models\TaskAutomationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemoveBoardMovesFromAutomationsTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_15_120000_remove_board_moves_from_board_automations.php'))->up();
    }

    public function test_saved_rules_lose_the_move_action_and_the_moved_trigger_without_losing_their_runs(): void
    {
        $comment = ['type' => 'comment', 'text' => 'Revisar'];
        $move = ['type' => 'move_board', 'board' => 'backlog', 'status' => null];
        $mixed = BoardAutomation::factory()->doing([$move, $comment])->create();
        $onlyMove = BoardAutomation::factory()->doing([$move])->create();
        $movedTrigger = BoardAutomation::factory()->triggeredBy(['type' => 'moved_to_board'])->doing([$comment])->create();
        $untouched = BoardAutomation::factory()->doing([$comment])->create(['enabled' => false]);
        $onlyMove->runs()->create(['task_id' => Task::factory()->create()->id, 'status' => TaskAutomationRun::ERROR, 'message' => 'x', 'ran_at' => now()]);

        $this->migrate();
        $this->migrate();

        $this->assertSame([[$comment], true], [$mixed->fresh()->actions, $mixed->fresh()->enabled]);
        $this->assertSame([[], false], [$onlyMove->fresh()->actions, $onlyMove->fresh()->enabled]);
        $this->assertSame(1, $onlyMove->runs()->count(), 'O histórico de execuções fica.');
        $this->assertSame([[$comment], false], [$movedTrigger->fresh()->actions, $movedTrigger->fresh()->enabled]);
        $this->assertSame([[$comment], false], [$untouched->fresh()->actions, $untouched->fresh()->enabled]);
    }
}
