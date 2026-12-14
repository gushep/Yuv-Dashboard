<?php

namespace Tests\Feature;

use App\Models\Task;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecoverMovedCustomValuesTest extends TestCase
{
    use RefreshDatabase;

    private function column(string $board, string $key, string $label, array $options = []): int
    {
        return DB::table('board_columns')->insertGetId([
            'board' => $board, 'key' => $key, 'label' => $label, 'type' => $options === [] ? 'text' : 'status',
            'settings' => $options === [] ? null : json_encode(['options' => array_map(fn (string $label): array => ['label' => $label, 'color' => null], $options)]),
            'position' => 500, 'hidden' => false, 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function value(Task $task, int $column, mixed $value): void
    {
        DB::table('task_custom_values')->insert(['task_id' => $task->id, 'board_column_id' => $column, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_08_144358_recover_custom_values_of_tasks_moved_to_tarefas.php'))->up();
    }

    public function test_values_left_in_funnel_and_backlog_columns_move_to_new_tarefas_columns_with_merged_options(): void
    {
        $funnelOrigin = $this->column('funil', 'origem', 'Origem', ['Interno', 'Cliente']);
        $backlogOrigin = $this->column('backlog', 'origem', 'Origem', ['Parceiro']);
        $requester = $this->column('funil', 'nome_solicitante', 'Nome solicitante');
        $fromFunnel = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $fromBacklog = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $stillInFunnel = Task::factory()->create(['board' => TaskBoard::Funnel]);
        $this->value($fromFunnel, $funnelOrigin, 'Cliente');
        $this->value($fromFunnel, $requester, 'Ana');
        $this->value($fromBacklog, $backlogOrigin, 'Parceiro');
        $this->value($stillInFunnel, $funnelOrigin, 'Interno');

        $this->migrate();
        $this->migrate();

        $origin = DB::table('board_columns')->where(['board' => 'tarefas', 'key' => 'origem'])->sole();
        $this->assertEqualsCanonicalizing(['Interno', 'Cliente', 'Parceiro'], array_column(json_decode($origin->settings, true)['options'], 'label'));
        $this->assertSame(1, DB::table('board_columns')->where(['board' => 'tarefas', 'key' => 'nome_solicitante'])->count());
        $this->assertSame($origin->id, DB::table('task_custom_values')->where('task_id', $fromFunnel->id)->where('value', json_encode('Cliente'))->value('board_column_id'));
        $this->assertSame($origin->id, DB::table('task_custom_values')->where('task_id', $fromBacklog->id)->value('board_column_id'));
        $this->assertSame($funnelOrigin, DB::table('task_custom_values')->where('task_id', $stillInFunnel->id)->value('board_column_id'), 'Task que ficou no Funil não muda.');
    }
}
