<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Colunas personalizadas globais: a tela Tarefas virou uma lista única e qualquer task (Funil, Backlog ou Tarefas) usa
 * as mesmas colunas, todas guardadas em Tarefas. Cada coluna ativa do Funil e do Backlog encontra a equivalente em
 * Tarefas (mesma chave e tipo; senão mesmo rótulo, sem acento e maiúsculas, e mesmo tipo) ou ganha uma cópia lá (chave
 * com sufixo _2, _3... quando a chave já existe com outro tipo); as opções são unidas pelo rótulo e os valores de
 * qualquer task passam para a coluna de Tarefas. Se a task já tem valor na coluna de Tarefas, esse valor fica e o outro
 * continua guardado na coluna de origem (contado no log). Depois a coluna de origem é arquivada, nunca apagada.
 *
 * As visões salvas (task_saved_views.config) passam a usar `custom:<chave em Tarefas>` no lugar de
 * `custom:<quadro>:<chave>` (colunas ocultas, ordem, recolhidas, agrupar, ordenar e regras do filtro, inclusive em
 * grupos). Pode rodar de novo sem efeito.
 */
return new class extends Migration
{
    private const BOARDS = ['funil', 'backlog'];

    public function up(): void
    {
        $keys = [];
        $moved = 0;
        $kept = 0;
        $sources = DB::table('board_columns')->whereIn('board', self::BOARDS)->where('is_system', false)->whereNull('archived_at')
            ->orderByRaw("case board when 'funil' then 0 else 1 end")->orderBy('position')->orderBy('id')->get();
        foreach ($sources as $source) {
            DB::transaction(function () use ($source, &$keys, &$moved, &$kept): void {
                $target = $this->targetFor($source);
                $keys["{$source->board}:{$source->key}"] = $target->key;
                foreach (DB::table('task_custom_values')->where('board_column_id', $source->id)->orderBy('id')->get(['id', 'task_id']) as $value) {
                    if (DB::table('task_custom_values')->where('task_id', $value->task_id)->where('board_column_id', $target->id)->exists()) {
                        $kept++;

                        continue;
                    }
                    DB::table('task_custom_values')->where('id', $value->id)->update(['board_column_id' => $target->id, 'updated_at' => now()]);
                    $moved++;
                }
                DB::table('board_columns')->where('id', $source->id)->update(['archived_at' => now(), 'updated_at' => now()]);
            });
        }
        $this->normalizeSavedViews($keys);
        if ($sources->isNotEmpty()) {
            Log::info("Colunas personalizadas consolidadas em Tarefas: {$sources->count()} coluna(s), {$moved} valor(es) repassado(s), {$kept} valor(es) mantido(s) na coluna de origem porque a task já tinha valor em Tarefas.");
        }
    }

    /** Coluna equivalente em Tarefas (mesma chave e tipo, ou mesmo rótulo e tipo), com as opções unidas; sem ela, uma cópia. */
    private function targetFor(object $source): object
    {
        $candidates = DB::table('board_columns')->where('board', 'tarefas')->where('is_system', false)->whereNull('archived_at')
            ->where('type', $source->type)->orderBy('position')->orderBy('id')->get();
        $existing = $candidates->firstWhere('key', $source->key)
            ?? $candidates->first(fn (object $candidate): bool => $this->normalize($candidate->label) === $this->normalize($source->label));
        if ($existing === null) {
            $key = $this->freeKey($source->key);
            $id = DB::table('board_columns')->insertGetId([
                'board' => 'tarefas', 'key' => $key, 'label' => $source->label, 'type' => $source->type, 'settings' => $source->settings,
                'position' => (int) DB::table('board_columns')->where('board', 'tarefas')->max('position') + 10,
                'hidden' => (bool) $source->hidden, 'archived_at' => null, 'monday_column_id' => $source->monday_column_id,
                'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return (object) ['id' => $id, 'key' => $key];
        }
        $settings = json_decode((string) $existing->settings, true) ?: [];
        $labels = array_column($settings['options'] ?? [], 'label');
        $added = false;
        foreach (json_decode((string) $source->settings, true)['options'] ?? [] as $option) {
            if (isset($option['label']) && ! in_array($option['label'], $labels, true)) {
                $settings['options'][] = $option;
                $labels[] = $option['label'];
                $added = true;
            }
        }
        if ($added) {
            DB::table('board_columns')->where('id', $existing->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }

        return (object) ['id' => (int) $existing->id, 'key' => $existing->key];
    }

    /** A chave pode existir em Tarefas com outro tipo (ou ser de uma coluna fixa): usa um sufixo livre. */
    private function freeKey(string $key): string
    {
        $candidate = $key;
        for ($suffix = 2; DB::table('board_columns')->where('board', 'tarefas')->where('key', $candidate)->exists(); $suffix++) {
            $candidate = "{$key}_{$suffix}";
        }

        return $candidate;
    }

    private function normalize(string $label): string
    {
        return Str::squish(mb_strtolower(Str::ascii($label)));
    }

    /**
     * Troca `custom:<quadro>:<chave>` (lista única) e, nas visões do Funil e do Backlog, `custom:<chave>` pela chave
     * da coluna em Tarefas.
     *
     * @param  array<string, string>  $keys  "<quadro>:<chave na origem>" => chave em Tarefas
     */
    private function normalizeSavedViews(array $keys): void
    {
        foreach (DB::table('task_saved_views')->whereNotNull('config')->orderBy('id')->get(['id', 'board', 'config']) as $view) {
            $config = json_decode((string) $view->config, true);
            if (! is_array($config)) {
                continue;
            }
            $column = fn (mixed $value): mixed => $this->column($value, (string) $view->board, $keys);
            $normalized = $config;
            foreach (['hiddenColumns', 'columnOrder', 'collapsedColumns'] as $list) {
                if (is_array($config[$list] ?? null)) {
                    $normalized[$list] = array_values(array_unique(array_map($column, $config[$list]), SORT_REGULAR));
                }
            }
            if (isset($config['groupBy'])) {
                $normalized['groupBy'] = $column($config['groupBy']);
            }
            if (isset($config['sort']['key'])) {
                $normalized['sort']['key'] = $column($config['sort']['key']);
            }
            if (is_array($config['filter']['rules'] ?? null)) {
                $normalized['filter']['rules'] = $this->rules($config['filter']['rules'], $column);
            }
            if ($normalized !== $config) {
                DB::table('task_saved_views')->where('id', $view->id)->update(['config' => json_encode($normalized, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $rules
     * @return array<int, mixed>
     */
    private function rules(array $rules, Closure $column): array
    {
        return array_map(function (mixed $rule) use ($column): mixed {
            if (! is_array($rule)) {
                return $rule;
            }
            if (is_array($rule['rules'] ?? null)) {
                $rule['rules'] = $this->rules($rule['rules'], $column);
            }
            if (isset($rule['column'])) {
                $rule['column'] = $column($rule['column']);
            }

            return $rule;
        }, $rules);
    }

    /**
     * @param  array<string, string>  $keys
     */
    private function column(mixed $value, string $board, array $keys): mixed
    {
        if (! is_string($value) || ! str_starts_with($value, 'custom:')) {
            return $value;
        }
        $key = substr($value, 7);
        $parts = explode(':', $key, 2);
        if (count($parts) === 2 && in_array($parts[0], ['funil', 'backlog', 'tarefas'], true)) {
            return 'custom:'.($keys[$key] ?? $parts[1]);
        }

        return 'custom:'.($keys["{$board}:{$key}"] ?? $key);
    }

    public function down(): void
    {
        // Os valores ficam nas colunas de Tarefas e as colunas de origem continuam guardadas (arquivadas): nada se perde.
    }
};
