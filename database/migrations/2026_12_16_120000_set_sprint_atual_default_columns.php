<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ordem padrão das colunas da visão padrão "Sprint atual" (contrato de UI da tela Tarefas, no AGENTS.md): Código → Nome
 * → Status → Prioridade → Tipo → Planejada → Tempo estimado → Tempo real → Mockup → Retrabalho → Bug produção → Nome
 * solicitante → Origem → Data do registro → Solução proposta → Quem é afetado? → Motivação para demanda do negócio →
 * Possível MRR, depois as demais na ordem do catálogo. Pessoas, Submission link, Form View e Espelho ficam ocultas (e
 * podem voltar por "Ocultar"); as colunas da lista ficam visíveis.
 *
 * Muda só `columnOrder` e `hiddenColumns` da visão padrão (compartilhada) "Sprint atual": filtro, agrupamento e o resto
 * ficam iguais, e os rascunhos pessoais (`task_view_drafts`) não mudam. As fixas entram pela chave; as personalizadas
 * pelo rótulo (sem acento e maiúsculas), aceitando o nome que ficou depois da união de colunas da 2026_12_15_134700
 * ("Solicitante", "MRR"). Coluna que não existe na base, ou arquivada, é ignorada. Pode rodar de novo sem efeito.
 */
return new class extends Migration
{
    private const VIEW = 'Sprint atual';

    /**
     * Ordem das colunas: chave de coluna fixa, ou lista de rótulos aceitos (o primeiro que existir vale).
     *
     * @var list<string|list<string>>
     */
    private const ORDER = [
        'id', 'name', 'status', 'priority', 'type', 'planned', 'estimateHours', 'realHours', ['Mockup'], 'rework', 'productionBug',
        ['Nome solicitante', 'Solicitante'], ['Origem'], ['Data do registro'], ['Solução proposta'], ['Quem é afetado?'],
        ['Motivação para demanda do negócio'], ['Possível MRR', 'MRR'],
    ];

    /**
     * Colunas ocultas por padrão: rótulos aceitos e, para "Pessoas", a coluna fixa dos responsáveis quando não houver
     * coluna com esse nome (é o nome da coluna de pessoas no Monday).
     *
     * @var list<array{0: list<string>, 1: string|null}>
     */
    private const HIDDEN = [
        [['Pessoas'], 'assignees'],
        [['Submission link'], null],
        [['Form View'], null],
        [['Espelho'], null],
    ];

    public function up(): void
    {
        $view = $this->view();
        if ($view === null) {
            return;
        }
        $columns = $this->columns();
        $listed = array_values(array_unique(array_filter(array_map(fn (string|array $spec): ?string => is_string($spec) ? $spec : $this->byLabel($columns, $spec), self::ORDER))));
        $rest = $columns->map(fn (object $column): string => $this->screenKey($column))->reject(fn (string $key): bool => in_array($key, $listed, true));
        $hide = array_filter(array_map(fn (array $spec): ?string => $this->byLabel($columns, $spec[0]) ?? $spec[1], self::HIDDEN));

        $config = json_decode((string) $view->config, true) ?: [];
        $hidden = array_values(array_unique([...($config['hiddenColumns'] ?? []), ...$hide]));
        $config['columnOrder'] = array_values(array_unique([...$listed, ...$rest]));
        $config['hiddenColumns'] = array_values(array_diff($hidden, $listed));

        DB::table('task_saved_views')->where('id', $view->id)->update(['config' => json_encode($config), 'updated_at' => now()]);
    }

    /**
     * Volta à visão sem ordem própria (a do catálogo) e mostra de novo as quatro colunas ocultadas aqui. Filtro,
     * agrupamento e as outras ocultas ficam como estão.
     */
    public function down(): void
    {
        $view = $this->view();
        if ($view === null) {
            return;
        }
        $columns = $this->columns();
        $hide = array_filter(array_map(fn (array $spec): ?string => $this->byLabel($columns, $spec[0]) ?? $spec[1], self::HIDDEN));
        $config = json_decode((string) $view->config, true) ?: [];
        unset($config['columnOrder']);
        $config['hiddenColumns'] = array_values(array_diff($config['hiddenColumns'] ?? [], $hide));

        DB::table('task_saved_views')->where('id', $view->id)->update(['config' => json_encode($config), 'updated_at' => now()]);
    }

    private function view(): ?object
    {
        return DB::table('task_saved_views')->where('shared', true)->where('name', self::VIEW)->orderBy('id')->first();
    }

    /**
     * Colunas ativas da lista única (fixas e personalizadas), na ordem do catálogo.
     *
     * @return Collection<int, object>
     */
    private function columns(): Collection
    {
        return DB::table('board_columns')->where('board', 'tarefas')->whereNull('archived_at')->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Chave na tela da primeira coluna cujo rótulo bate com um dos aceitos, na ordem deles.
     *
     * @param  Collection<int, object>  $columns
     * @param  list<string>  $labels
     */
    private function byLabel(Collection $columns, array $labels): ?string
    {
        foreach ($labels as $label) {
            $column = $columns->first(fn (object $column): bool => $this->normalize($column->label) === $this->normalize($label));
            if ($column !== null) {
                return $this->screenKey($column);
            }
        }

        return null;
    }

    private function screenKey(object $column): string
    {
        return $column->is_system ? $column->key : 'custom:'.$column->key;
    }

    private function normalize(string $label): string
    {
        return Str::squish(mb_strtolower(Str::ascii($label)));
    }
};
