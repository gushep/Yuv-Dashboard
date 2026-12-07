<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Os atalhos Bug prod., Melhorias e Retrabalho da antiga tela Tarefas viram visualizações compartilhadas do quadro
     * Tarefas, criadas pelo sistema (sem dono). O filtro usa a coluna personalizada de caixa de seleção com um desses
     * nomes, quando o quadro tiver; senão, o campo fixo da task. Roda de novo sem duplicar (mesmo padrão de
     * 2026_12_04_100100).
     *
     * @var list<array{name: string, column: string, aliases: list<string>}>
     */
    private const VIEWS = [
        ['name' => 'Bug prod.', 'column' => 'productionBug', 'aliases' => ['bug producao', 'bug de producao', 'bug prod', 'bug prod.', 'bugs producao']],
        ['name' => 'Melhorias', 'column' => 'newFeature', 'aliases' => ['melhorias', 'melhoria', 'nova funcionalidade', 'novas funcionalidades', 'valor agregado']],
        ['name' => 'Retrabalho', 'column' => 'rework', 'aliases' => ['retrabalho', 'retrabalhos']],
    ];

    public function up(): void
    {
        $custom = DB::table('board_columns')->where('board', 'tarefas')->where('is_system', false)->whereNull('archived_at')
            ->where('type', 'checkbox')->orderBy('position')->get(['key', 'label']);
        $now = now();
        foreach (self::VIEWS as $view) {
            $exists = DB::table('task_saved_views')->where('board', 'tarefas')->where('shared', true)->where('name', $view['name'])->exists();
            if ($exists) {
                continue;
            }
            $match = $custom->first(fn (object $column): bool => in_array($this->normalize($column->label), $view['aliases'], true));
            $config = [
                'filter' => ['conjunction' => 'and', 'rules' => [['column' => $match ? 'custom:'.$match->key : $view['column'], 'operator' => 'checked']]],
                'groupBy' => 'sprints',
            ];
            $position = (int) DB::table('task_saved_views')->where('board', 'tarefas')->where('shared', true)->max('position') + 1;
            DB::table('task_saved_views')->insert([
                'user_id' => null, 'name' => $view['name'], 'board' => 'tarefas', 'shared' => true, 'position' => $position,
                'filters' => json_encode([]), 'config' => json_encode($config), 'mode' => 'list', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Tira só essas visualizações do sistema; as criadas pelas pessoas ficam.
     */
    public function down(): void
    {
        DB::table('task_saved_views')->where('board', 'tarefas')->whereNull('user_id')
            ->whereIn('name', array_column(self::VIEWS, 'name'))->delete();
    }

    private function normalize(string $label): string
    {
        return Str::lower(Str::ascii(trim($label)));
    }
};
