<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConsolidateCustomColumnsTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<string> $options */
    private function column(string $board, string $key, string $label, string $type = 'text', array $options = []): int
    {
        return DB::table('board_columns')->insertGetId([
            'board' => $board, 'key' => $key, 'label' => $label, 'type' => $type,
            'settings' => $options === [] ? null : json_encode(['options' => array_map(fn (string $label): array => ['label' => $label, 'color' => null], $options)]),
            'position' => 500, 'hidden' => false, 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function value(Task $task, int $column, mixed $value): void
    {
        DB::table('task_custom_values')->insert(['task_id' => $task->id, 'board_column_id' => $column, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function columnOf(Task $task, mixed $value): ?int
    {
        return DB::table('task_custom_values')->where('task_id', $task->id)->where('value', json_encode($value))->value('board_column_id');
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_15_120200_consolidate_custom_columns_into_tarefas.php'))->up();
    }

    public function test_funnel_and_backlog_columns_become_the_global_tarefas_columns_without_losing_values(): void
    {
        $origin = $this->column('tarefas', 'origem', 'Origem', 'status', ['Cliente']);
        $requester = $this->column('tarefas', 'solicitante', 'Nome do  solicitante');
        $points = $this->column('tarefas', 'pontos', 'Pontos', 'number');
        $funnelOrigin = $this->column('funil', 'origem', 'Origem', 'status', ['Interno', 'Cliente']);
        $backlogOrigin = $this->column('backlog', 'origem', 'Origem', 'status', ['Parceiro']);
        $funnelRequester = $this->column('funil', 'nome_do_solicitante', 'Nome do Solicitante');
        $funnelPoints = $this->column('funil', 'pontos', 'Pontos');
        $archived = $this->column('backlog', 'antiga', 'Antiga');
        DB::table('board_columns')->where('id', $archived)->update(['archived_at' => now()->subDay()]);
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $movedEarlier = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $both = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $this->value($demand, $funnelOrigin, 'Interno');
        $this->value($demand, $funnelRequester, 'Ana');
        $this->value($demand, $funnelPoints, 'muitos');
        $this->value($item, $backlogOrigin, 'Parceiro');
        $this->value($item, $archived, 'guardado');
        $this->value($movedEarlier, $funnelOrigin, 'Cliente');
        $this->value($both, $origin, 'Cliente');
        $this->value($both, $funnelOrigin, 'Interno');

        $this->migrate();
        $this->migrate();

        $this->assertEqualsCanonicalizing(['Cliente', 'Interno', 'Parceiro'], array_column(json_decode(DB::table('board_columns')->find($origin)->settings, true)['options'], 'label'));
        $this->assertSame([$origin, $origin, $origin], [$this->columnOf($demand, 'Interno'), $this->columnOf($item, 'Parceiro'), $this->columnOf($movedEarlier, 'Cliente')]);
        $this->assertSame($requester, $this->columnOf($demand, 'Ana'), 'Mesmo rótulo (sem acento, maiúsculas e espaços extras) e mesmo tipo é a mesma coluna.');
        $copy = DB::table('board_columns')->where(['board' => 'tarefas', 'key' => 'pontos_2'])->sole();
        $this->assertSame(['text', $copy->id], [$copy->type, $this->columnOf($demand, 'muitos')]);
        $this->assertNotSame($points, $copy->id);
        $this->assertSame([$origin, $funnelOrigin], [$this->columnOf($both, 'Cliente'), $this->columnOf($both, 'Interno')], 'O valor que a task já tinha em Tarefas fica; o outro continua guardado na origem.');
        $this->assertSame(0, DB::table('board_columns')->whereIn('board', ['funil', 'backlog'])->where('is_system', false)->whereNull('archived_at')->count());
        $this->assertSame($archived, $this->columnOf($item, 'guardado'), 'Coluna que já estava arquivada fica como está.');
        $this->assertSame(4, DB::table('board_columns')->where('board', 'tarefas')->count());
    }

    public function test_saved_views_use_the_key_of_the_global_column(): void
    {
        $this->column('tarefas', 'pontos', 'Pontos', 'number');
        $this->column('funil', 'pontos', 'Pontos');
        $this->column('backlog', 'origem', 'Origem', 'status', ['Cliente']);
        $user = User::factory()->create();
        $view = fn (string $board, array $config): int => DB::table('task_saved_views')->insertGetId([
            'user_id' => $user->id, 'name' => "Visão {$board}", 'board' => $board, 'filters' => '{}', 'mode' => 'list',
            'config' => json_encode($config), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unified = $view('tarefas', [
            'hiddenColumns' => ['custom:funil:pontos', 'custom:tarefas:pontos', 'status'],
            'columnOrder' => ['name', 'custom:backlog:origem'], 'collapsedColumns' => ['custom:tarefas:pontos'],
            'groupBy' => 'custom:backlog:origem', 'sort' => ['key' => 'custom:funil:pontos', 'direction' => 'asc'],
            'filter' => ['conjunction' => 'and', 'rules' => [
                ['column' => 'custom:backlog:origem', 'operator' => 'is', 'value' => ['Cliente']],
                ['conjunction' => 'or', 'rules' => [['column' => 'custom:funil:pontos', 'operator' => 'not_empty'], ['column' => 'status', 'operator' => 'empty']]],
            ]],
        ]);
        $funnel = $view('funil', ['hiddenColumns' => ['custom:pontos'], 'filter' => ['conjunction' => 'and', 'rules' => []]]);

        $this->migrate();
        $this->migrate();

        $config = json_decode(DB::table('task_saved_views')->find($unified)->config, true);
        $this->assertSame(['custom:pontos_2', 'custom:pontos', 'status'], $config['hiddenColumns']);
        $this->assertSame([['name', 'custom:origem'], ['custom:pontos'], 'custom:origem', 'custom:pontos_2'], [$config['columnOrder'], $config['collapsedColumns'], $config['groupBy'], $config['sort']['key']]);
        $this->assertSame('custom:origem', $config['filter']['rules'][0]['column']);
        $this->assertSame(['custom:pontos_2', 'status'], array_column($config['filter']['rules'][1]['rules'], 'column'));
        $this->assertSame(['custom:pontos_2'], json_decode(DB::table('task_saved_views')->find($funnel)->config, true)['hiddenColumns']);
    }
}
