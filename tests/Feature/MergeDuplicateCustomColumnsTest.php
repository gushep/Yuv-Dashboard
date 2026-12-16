<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MergeDuplicateCustomColumnsTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<array{0: string, 1: ?string}> $options rótulo e cor */
    private function column(string $key, string $label, string $type = 'text', array $options = []): int
    {
        return DB::table('board_columns')->insertGetId([
            'board' => 'tarefas', 'key' => $key, 'label' => $label, 'type' => $type,
            'settings' => $options === [] ? null : json_encode(['options' => array_map(fn (array $option): array => ['label' => $option[0], 'color' => $option[1]], $options)]),
            'position' => 500, 'hidden' => false, 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function value(Task $task, int $column, mixed $value): void
    {
        DB::table('task_custom_values')->insert([
            'task_id' => $task->id, 'board_column_id' => $column, 'value' => json_encode($value),
            'value_text' => is_array($value) ? '|'.implode('|', $value).'|' : $value, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function valueOf(Task $task, int $column): mixed
    {
        $value = DB::table('task_custom_values')->where('task_id', $task->id)->where('board_column_id', $column)->value('value');

        return $value === null ? null : json_decode($value, true);
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_15_134700_merge_duplicate_custom_columns.php'))->up();
    }

    /** @return list<array{label: string, color: ?string}> */
    private function optionsOf(int $column): array
    {
        return json_decode(DB::table('board_columns')->find($column)->settings, true)['options'];
    }

    public function test_each_pair_moves_the_source_values_into_the_target_and_archives_the_source(): void
    {
        $solution = $this->column('solucao_proposta', 'Solução proposta', 'long_text');
        $solutionText = $this->column('solucao_proposta_2', 'Solução proposta');
        $affected = $this->column('quem_e_afetado_2', 'Quem é afetado?', 'tags', [['Clientes', '#00c875']]);
        $affectedStatus = $this->column('quem_e_afetado', 'Quem é afetado?', 'status', [['Clientes', '#111111'], ['Time interno', '#fdab3d']]);
        $requester = $this->column('solicitante', 'Solicitante');
        $requesterName = $this->column('nome_solicitante', 'Nome solicitante');
        $mrr = $this->column('mrr', 'MRR', 'status', [['Alto', '#e2445c']]);
        $possibleMrr = $this->column('possivel_mrr', 'Possível MRR', 'status', [['Alto', null], ['Baixo', '#579bfc']]);
        $empty = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $both = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $this->value($empty, $solutionText, 'Usar fila');
        $this->value($empty, $affectedStatus, 'Time interno');
        $this->value($empty, $requesterName, 'Ana');
        $this->value($empty, $possibleMrr, 'Baixo');
        $this->value($both, $solution, 'Destino');
        $this->value($both, $solutionText, 'Origem');
        $this->value($both, $mrr, 'Alto');
        $this->value($both, $possibleMrr, 'Baixo');

        $this->migrate();
        $this->migrate();

        $this->assertSame(['Usar fila', ['Time interno'], 'Ana', 'Baixo'], [$this->valueOf($empty, $solution), $this->valueOf($empty, $affected), $this->valueOf($empty, $requester), $this->valueOf($empty, $mrr)]);
        $this->assertSame('|Time interno|', DB::table('task_custom_values')->where('task_id', $empty->id)->where('board_column_id', $affected)->value('value_text'));
        $this->assertSame(['Destino', 'Origem', 'Alto', 'Baixo'], [$this->valueOf($both, $solution), $this->valueOf($both, $solutionText), $this->valueOf($both, $mrr), $this->valueOf($both, $possibleMrr)], 'Com os dois preenchidos, o destino fica e a origem guarda o seu.');
        $this->assertSame([['label' => 'Clientes', 'color' => '#00c875'], ['label' => 'Time interno', 'color' => '#fdab3d']], $this->optionsOf($affected));
        $this->assertSame([['label' => 'Alto', 'color' => '#e2445c'], ['label' => 'Baixo', 'color' => '#579bfc']], $this->optionsOf($mrr));
        $this->assertSame(4, DB::table('board_columns')->whereIn('id', [$solutionText, $affectedStatus, $requesterName, $possibleMrr])->whereNotNull('archived_at')->count());
        $this->assertSame(0, DB::table('board_columns')->whereIn('id', [$solution, $affected, $requester, $mrr])->whereNotNull('archived_at')->count());
    }

    public function test_missing_or_renamed_pairs_are_skipped(): void
    {
        $mrr = $this->column('mrr', 'MRR', 'status', [['Alto', null]]);
        $renamed = $this->column('possivel_mrr', 'Receita futura', 'status', [['Alto', null]]);
        $requesterName = $this->column('nome_solicitante', 'Nome solicitante');

        $this->migrate();

        $this->assertSame(0, DB::table('board_columns')->whereIn('id', [$mrr, $renamed, $requesterName])->whereNotNull('archived_at')->count());
    }

    public function test_saved_views_and_drafts_point_to_the_target_and_drop_the_demand_column(): void
    {
        $this->column('mrr', 'MRR', 'status', [['Alto', null]]);
        $this->column('possivel_mrr', 'Possível MRR', 'status', [['Alto', null]]);
        $this->column('quem_e_afetado_2', 'Quem é afetado?', 'tags');
        $this->column('quem_e_afetado', 'Quem é afetado?', 'status');
        $this->column('solicitante', 'Solicitante');
        $this->column('nome_solicitante', 'Nome solicitante');
        $user = User::factory()->create();
        $config = [
            'hiddenColumns' => ['custom:mrr', 'custom:solicitante', 'custom:nome_solicitante', 'demand'],
            'columnOrder' => ['name', 'custom:possivel_mrr', 'custom:mrr', 'demand'], 'collapsedColumns' => ['custom:quem_e_afetado'],
            'groupBy' => 'demand', 'sort' => ['key' => 'custom:possivel_mrr', 'direction' => 'desc'],
            'filter' => ['conjunction' => 'and', 'rules' => [
                ['column' => 'custom:quem_e_afetado', 'operator' => 'is', 'value' => ['Clientes']],
                ['column' => 'demand', 'operator' => 'not_empty'],
                ['conjunction' => 'or', 'rules' => [['column' => 'custom:possivel_mrr', 'operator' => 'not_empty'], ['column' => 'status', 'operator' => 'empty']]],
                ['conjunction' => 'or', 'rules' => [['column' => 'demand', 'operator' => 'empty']]],
            ]],
        ];
        $view = DB::table('task_saved_views')->insertGetId([
            'user_id' => $user->id, 'name' => 'Funil', 'board' => 'tarefas', 'filters' => '{}', 'mode' => 'list',
            'config' => json_encode($config), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $draft = DB::table('task_view_drafts')->insertGetId(['user_id' => $user->id, 'task_saved_view_id' => $view, 'mode' => 'list', 'config' => json_encode($config), 'created_at' => now(), 'updated_at' => now()]);

        $this->migrate();
        $this->migrate();

        foreach ([DB::table('task_saved_views')->find($view)->config, DB::table('task_view_drafts')->find($draft)->config] as $json) {
            $normalized = json_decode($json, true);
            $this->assertSame(['custom:solicitante'], $normalized['hiddenColumns'], 'MRR aparece porque "Possível MRR" estava à vista; Solicitante segue oculto porque as duas estavam ocultas.');
            $this->assertSame([['name', 'custom:mrr'], ['custom:quem_e_afetado_2'], null], [$normalized['columnOrder'], $normalized['collapsedColumns'], $normalized['groupBy']]);
            $this->assertSame(['key' => 'custom:mrr', 'direction' => 'desc'], $normalized['sort']);
            $this->assertSame([
                ['column' => 'custom:quem_e_afetado_2', 'operator' => 'is', 'value' => ['Clientes']],
                ['conjunction' => 'or', 'rules' => [['column' => 'custom:mrr', 'operator' => 'not_empty'], ['column' => 'status', 'operator' => 'empty']]],
            ], $normalized['filter']['rules']);
        }
    }
}
