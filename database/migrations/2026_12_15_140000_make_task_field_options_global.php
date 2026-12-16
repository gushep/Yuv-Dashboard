<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * As opções de status, tipo, prioridade e planejada viram um catálogo global (task_field_options com `board` vazio), que
 * vale para as tasks de qualquer quadro. Por campo, as opções ativas são unidas pelo rótulo sem acento, maiúsculas e
 * espaços extras ("Média" = "Media"; "Crítica" e "Crítico" continuam separadas), na ordem do fluxo: Funil, Backlog,
 * Tarefas e por fim as gerais que já existiam. Fica a cor da primeira e o rótulo com acento, quando uma das grafias tem.
 * As opções por quadro são arquivadas, nunca apagadas.
 *
 * Os valores gravados com outra grafia passam para o rótulo que ficou: nas tasks (sem evento no histórico, contado no
 * log), nas regras de filtro das visões salvas e dos rascunhos e nas automações (gatilho, condições e ações). Pode rodar
 * de novo sem efeito.
 */
return new class extends Migration
{
    private const FIELDS = ['status', 'type', 'priority', 'planned'];

    /** Coluna do filtro das visões (chave da tela) de cada campo. */
    private const VIEW_COLUMNS = ['status' => 'status', 'type' => 'type', 'priority' => 'priority', 'planned' => 'planned'];

    public function up(): void
    {
        $canonical = [];
        foreach (self::FIELDS as $field) {
            $canonical[$field] = DB::transaction(fn (): array => $this->unify($field));
        }
        $tasks = 0;
        foreach ($canonical as $field => $labels) {
            $tasks += $this->normalizeTasks($field, $labels);
        }
        $this->normalizeConfigs('task_saved_views', $canonical);
        $this->normalizeConfigs('task_view_drafts', $canonical);
        $this->normalizeAutomations($canonical);
        Log::info("Opções dos campos das tasks unidas num catálogo global: {$tasks} task(s) com o rótulo corrigido para a grafia que ficou (sem histórico).");
    }

    /**
     * Une as opções ativas do campo no catálogo global e arquiva as opções por quadro.
     *
     * @return array<string, string> rótulo normalizado => rótulo que ficou
     */
    private function unify(string $field): array
    {
        $rows = DB::table('task_field_options')->where('field', $field)->whereNull('archived_at')
            ->orderByRaw("case board when 'funil' then 0 when 'backlog' then 1 when 'tarefas' then 2 else 3 end")
            ->orderBy('position')->orderBy('id')->get();
        $catalog = [];
        foreach ($rows as $row) {
            $label = Str::squish((string) $row->label);
            $key = $this->normalize($label);
            if ($key === '') {
                continue;
            }
            if (! isset($catalog[$key])) {
                $catalog[$key] = ['label' => $label, 'color' => $row->color];
            } elseif (! $this->hasAccent($catalog[$key]['label']) && $this->hasAccent($label)) {
                $catalog[$key]['label'] = $label;
            }
        }
        $global = DB::table('task_field_options')->where('field', $field)->whereNull('board')->orderBy('id')->get()
            ->groupBy(fn (object $row): string => $this->normalize((string) $row->label));
        $position = 0;
        foreach ($catalog as $key => $option) {
            $existing = $global->get($key, collect())->sortBy(fn (object $row): bool => $row->archived_at !== null)->values();
            $keep = $existing->firstWhere('label', $option['label']) ?? $existing->first();
            $values = ['label' => $option['label'], 'color' => $option['color'], 'position' => $position++, 'archived_at' => null, 'updated_at' => now()];
            if ($keep === null) {
                DB::table('task_field_options')->insert(['field' => $field, 'board' => null, ...$values, 'created_at' => now()]);
            } else {
                DB::table('task_field_options')->whereIn('id', $existing->where('id', '!=', $keep->id)->whereNull('archived_at')->pluck('id'))->update(['archived_at' => now(), 'updated_at' => now()]);
                DB::table('task_field_options')->where('id', $keep->id)->update($values);
            }
        }
        DB::table('task_field_options')->where('field', $field)->whereNotNull('board')->whereNull('archived_at')->update(['archived_at' => now(), 'updated_at' => now()]);

        return array_map(fn (array $option): string => $option['label'], $catalog);
    }

    /**
     * Tasks (inclusive arquivadas e na lixeira) com o valor em outra grafia passam para o rótulo do catálogo.
     *
     * @param  array<string, string>  $labels
     */
    private function normalizeTasks(string $field, array $labels): int
    {
        $count = 0;
        foreach (DB::table('tasks')->whereNotNull($field)->distinct()->pluck($field) as $value) {
            $label = $labels[$this->normalize((string) $value)] ?? null;
            if ($label !== null && $label !== $value) {
                $count += DB::table('tasks')->where($field, $value)->update([$field => $label]);
            }
        }

        return $count;
    }

    /**
     * @param  array<string, array<string, string>>  $canonical
     */
    private function normalizeConfigs(string $table, array $canonical): void
    {
        foreach (DB::table($table)->whereNotNull('config')->orderBy('id')->get(['id', 'config']) as $row) {
            $config = json_decode((string) $row->config, true);
            if (! is_array($config) || ! is_array($config['filter']['rules'] ?? null)) {
                continue;
            }
            $normalized = $config;
            $normalized['filter']['rules'] = $this->rules($config['filter']['rules'], $canonical);
            if ($normalized !== $config) {
                DB::table($table)->where('id', $row->id)->update(['config' => json_encode($normalized, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $rules
     * @param  array<string, array<string, string>>  $canonical
     * @return array<int, mixed>
     */
    private function rules(array $rules, array $canonical): array
    {
        return array_map(function (mixed $rule) use ($canonical): mixed {
            if (! is_array($rule)) {
                return $rule;
            }
            if (is_array($rule['rules'] ?? null)) {
                $rule['rules'] = $this->rules($rule['rules'], $canonical);
            }
            $field = array_search($rule['column'] ?? null, self::VIEW_COLUMNS, true);
            if ($field !== false && array_key_exists('value', $rule)) {
                $rule['value'] = $this->canonicalValue($rule['value'], $canonical[$field]);
            }

            return $rule;
        }, $rules);
    }

    /**
     * Gatilhos (status mudou para / campo mudou de-para), condições e ações "alterar campo" com os rótulos do catálogo.
     *
     * @param  array<string, array<string, string>>  $canonical
     */
    private function normalizeAutomations(array $canonical): void
    {
        foreach (DB::table('board_automations')->orderBy('id')->get(['id', 'trigger', 'conditions', 'actions']) as $automation) {
            $trigger = json_decode((string) $automation->trigger, true) ?: [];
            $conditions = json_decode((string) $automation->conditions, true) ?: [];
            $actions = json_decode((string) $automation->actions, true) ?: [];
            $changes = [];
            $newTrigger = $trigger;
            if (($trigger['type'] ?? null) === 'status_changed' && isset($trigger['to'])) {
                $newTrigger['to'] = $this->canonicalValue($trigger['to'], $canonical['status']);
            }
            if (($trigger['type'] ?? null) === 'field_changed' && isset($canonical[$trigger['field'] ?? ''])) {
                foreach (['from', 'to'] as $key) {
                    if (array_key_exists($key, $trigger)) {
                        $newTrigger[$key] = $this->canonicalValue($trigger[$key], $canonical[$trigger['field']]);
                    }
                }
            }
            $map = fn (array $items): array => array_map(fn (mixed $item): mixed => is_array($item) && isset($canonical[$item['field'] ?? '']) && array_key_exists('value', $item)
                ? [...$item, 'value' => $this->canonicalValue($item['value'], $canonical[$item['field']])] : $item, $items);
            foreach (['trigger' => [$trigger, $newTrigger], 'conditions' => [$conditions, $map($conditions)], 'actions' => [$actions, $map($actions)]] as $column => [$before, $after]) {
                if ($after !== $before) {
                    $changes[$column] = json_encode($after, JSON_UNESCAPED_UNICODE);
                }
            }
            if ($changes !== []) {
                DB::table('board_automations')->where('id', $automation->id)->update([...$changes, 'updated_at' => now()]);
            }
        }
    }

    /**
     * Rótulo (ou lista de rótulos) na grafia do catálogo; o que não está no catálogo fica como está.
     *
     * @param  array<string, string>  $labels
     */
    private function canonicalValue(mixed $value, array $labels): mixed
    {
        if (is_array($value)) {
            return array_values(array_unique(array_map(fn (mixed $item): mixed => $this->canonicalValue($item, $labels), $value), SORT_REGULAR));
        }

        return is_string($value) ? ($labels[$this->normalize($value)] ?? $value) : $value;
    }

    private function normalize(string $label): string
    {
        return Str::squish(mb_strtolower(Str::ascii($label)));
    }

    private function hasAccent(string $label): bool
    {
        return Str::ascii($label) !== $label;
    }

    public function down(): void
    {
        // As opções por quadro continuam guardadas (arquivadas) e os rótulos corrigidos já eram a mesma opção: nada se perde.
    }
};
