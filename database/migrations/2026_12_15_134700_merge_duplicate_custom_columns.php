<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Depois de unir as colunas do Funil e do Backlog em Tarefas (2026_12_15_120200) e de as visões virarem globais (roda
 * depois dos rascunhos de visão, 2026_12_15_134536), quatro campos ficaram repetidos com
 * outro tipo ou outro nome. Cada par junta a coluna de origem na de destino:
 *
 * - "Solução proposta" (texto longo) ← "Solução proposta" (texto);
 * - "Quem é afetado?" (etiquetas) ← "Quem é afetado?" (status): o status vira uma etiqueta, e as opções são unidas;
 * - "Solicitante" (texto) ← "Nome solicitante" (texto);
 * - "MRR" (status) ← "Possível MRR" (status), com as opções unidas.
 *
 * As colunas são achadas pela chave do import e, se a chave não bater, pelo rótulo (sem acento e maiúsculas) e tipo; a
 * coluna renomeada pelo usuário para outra coisa não entra, e o par que não existe é pulado. O valor da origem passa
 * para o destino quando a task não tem valor lá; se tem, o destino fica e o da origem continua guardado na coluna de
 * origem (contado no log). Depois a origem é arquivada, nunca apagada.
 *
 * As visões salvas e os rascunhos delas trocam `custom:<origem>` por `custom:<destino>` (o destino fica visível se uma
 * das duas estava visível) e deixam de citar a coluna fixa `demand` ("Conectar quadros"), que saiu das telas. As regras
 * de filtro de status valem iguais em etiquetas ("é"/"não é" conferem se a lista tem a etiqueta). Pode rodar de novo
 * sem efeito.
 */
return new class extends Migration
{
    /** Pares: [chave, rótulo e tipo do destino] ← [chave, rótulo e tipo da origem]. */
    private const PAIRS = [
        [['solucao_proposta', 'Solução proposta', 'long_text'], ['solucao_proposta_2', 'Solução proposta', 'text']],
        [['quem_e_afetado_2', 'Quem é afetado?', 'tags'], ['quem_e_afetado', 'Quem é afetado?', 'status']],
        [['solicitante', 'Solicitante', 'text'], ['nome_solicitante', 'Nome solicitante', 'text']],
        [['mrr', 'MRR', 'status'], ['possivel_mrr', 'Possível MRR', 'status']],
    ];

    /** Coluna fixa que saiu das telas: as visões deixam de citá-la. */
    private const REMOVED_SYSTEM_COLUMNS = ['demand'];

    public function up(): void
    {
        $keys = [];
        foreach (self::PAIRS as [$targetSpec, $sourceSpec]) {
            $target = $this->find(...$targetSpec);
            $source = $this->find(...$sourceSpec);
            if ($target === null || $source === null || $target->id === $source->id) {
                continue;
            }
            [$moved, $kept] = DB::transaction(fn (): array => $this->merge($source, $target));
            $keys[$source->key] = $target->key;
            Log::info("Coluna \"{$source->label}\" ({$source->key}) unida em \"{$target->label}\" ({$target->key}): {$moved} valor(es) repassado(s), {$kept} mantido(s) na coluna de origem (arquivada) porque a task já tinha valor no destino.");
        }
        $this->normalizeConfigs('task_saved_views', $keys);
        $this->normalizeConfigs('task_view_drafts', $keys);
    }

    /** Coluna personalizada ativa de Tarefas com o tipo e o rótulo esperados; a de mesma chave tem preferência. */
    private function find(string $key, string $label, string $type): ?object
    {
        $candidates = DB::table('board_columns')->where('board', 'tarefas')->where('is_system', false)->whereNull('archived_at')
            ->where('type', $type)->orderBy('position')->orderBy('id')->get()
            ->filter(fn (object $column): bool => $this->normalize($column->label) === $this->normalize($label));

        return $candidates->firstWhere('key', $key) ?? $candidates->first();
    }

    /**
     * Passa os valores da origem para o destino (onde a task não tem valor), une as opções e arquiva a origem.
     *
     * @return array{0: int, 1: int} valores repassados e mantidos na origem
     */
    private function merge(object $source, object $target): array
    {
        $toTags = $source->type === 'status' && $target->type === 'tags';
        $moved = 0;
        $kept = 0;
        $labels = [];
        foreach (DB::table('task_custom_values')->where('board_column_id', $source->id)->orderBy('id')->get() as $value) {
            if (DB::table('task_custom_values')->where('task_id', $value->task_id)->where('board_column_id', $target->id)->exists()) {
                $kept++;

                continue;
            }
            $changes = ['board_column_id' => $target->id, 'updated_at' => now()];
            if ($toTags) {
                $label = (string) json_decode((string) $value->value, true);
                $labels[] = $label;
                $changes += ['value' => json_encode([$label]), 'value_text' => "|{$label}|", 'value_number' => null];
            }
            DB::table('task_custom_values')->where('id', $value->id)->update($changes);
            $moved++;
        }
        $this->mergeOptions($source, $target, $labels);
        DB::table('board_columns')->where('id', $source->id)->update(['archived_at' => now(), 'updated_at' => now()]);

        return [$moved, $kept];
    }

    /**
     * Opções do destino mais as da origem que faltam (pelo rótulo, com a cor da origem) e os rótulos gravados que não
     * estão em nenhuma das duas (sem cor), para o valor repassado continuar válido.
     *
     * @param  list<string>  $used
     */
    private function mergeOptions(object $source, object $target, array $used): void
    {
        if (! in_array($target->type, ['status', 'tags'], true)) {
            return;
        }
        $settings = json_decode((string) $target->settings, true) ?: [];
        $options = $settings['options'] ?? [];
        $labels = array_column($options, 'label');
        $extra = array_map(fn (string $label): array => ['label' => $label, 'color' => null], $used);
        $added = false;
        foreach ([...(json_decode((string) $source->settings, true)['options'] ?? []), ...$extra] as $option) {
            if (isset($option['label']) && $option['label'] !== '' && ! in_array($option['label'], $labels, true)) {
                $options[] = ['label' => $option['label'], 'color' => $option['color'] ?? null];
                $labels[] = $option['label'];
                $added = true;
            }
        }
        if ($added) {
            $settings['options'] = $options;
            DB::table('board_columns')->where('id', $target->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }
    }

    private function normalize(string $label): string
    {
        return Str::squish(mb_strtolower(Str::ascii($label)));
    }

    /**
     * Troca as colunas de origem pelas de destino e tira a coluna `demand` da configuração de cada visão (ou rascunho).
     *
     * @param  array<string, string>  $keys  chave da origem => chave do destino
     */
    private function normalizeConfigs(string $table, array $keys): void
    {
        $map = [];
        foreach ($keys as $from => $to) {
            $map["custom:{$from}"] = "custom:{$to}";
        }
        foreach (DB::table($table)->whereNotNull('config')->orderBy('id')->get(['id', 'config']) as $row) {
            $config = json_decode((string) $row->config, true);
            if (! is_array($config)) {
                continue;
            }
            $normalized = $this->normalizeConfig($config, $map);
            if ($normalized !== $config) {
                DB::table($table)->where('id', $row->id)->update(['config' => json_encode($normalized, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $map
     * @return array<string, mixed>
     */
    private function normalizeConfig(array $config, array $map): array
    {
        $removed = fn (mixed $column): bool => in_array($column, self::REMOVED_SYSTEM_COLUMNS, true);
        $column = fn (mixed $value): mixed => is_string($value) ? ($map[$value] ?? $value) : $value;
        $normalized = $config;
        if (is_array($config['hiddenColumns'] ?? null)) {
            $hidden = $config['hiddenColumns'];
            foreach ($map as $from => $to) {
                if (in_array($to, $hidden, true) && ! in_array($from, $hidden, true)) {
                    $hidden = array_values(array_diff($hidden, [$to]));
                }
            }
            $normalized['hiddenColumns'] = $this->cleanList($hidden, $column, $removed);
        }
        foreach (['columnOrder', 'collapsedColumns'] as $list) {
            if (is_array($config[$list] ?? null)) {
                $normalized[$list] = $this->cleanList($config[$list], $column, $removed);
            }
        }
        if (isset($config['groupBy'])) {
            $normalized['groupBy'] = $removed($config['groupBy']) ? null : $column($config['groupBy']);
        }
        if (isset($config['sort']['key'])) {
            $normalized['sort'] = $removed($config['sort']['key']) ? ['key' => 'position', 'direction' => 'asc'] : [...$config['sort'], 'key' => $column($config['sort']['key'])];
        }
        if (is_array($config['filter']['rules'] ?? null)) {
            $normalized['filter']['rules'] = $this->rules($config['filter']['rules'], $column, $removed);
        }

        return $normalized;
    }

    /**
     * @param  array<int, mixed>  $list
     * @return list<mixed>
     */
    private function cleanList(array $list, Closure $column, Closure $removed): array
    {
        return array_values(array_unique(array_map($column, array_filter($list, fn (mixed $item): bool => ! $removed($item))), SORT_REGULAR));
    }

    /**
     * Regras do filtro (e dos grupos) com a coluna trocada; as da coluna retirada saem, e o grupo que fica vazio também.
     *
     * @param  array<int, mixed>  $rules
     * @return list<mixed>
     */
    private function rules(array $rules, Closure $column, Closure $removed): array
    {
        $result = [];
        foreach ($rules as $rule) {
            if (is_array($rule) && is_array($rule['rules'] ?? null)) {
                $rule['rules'] = $this->rules($rule['rules'], $column, $removed);
                if ($rule['rules'] === []) {
                    continue;
                }
            } elseif (is_array($rule) && isset($rule['column'])) {
                if ($removed($rule['column'])) {
                    continue;
                }
                $rule['column'] = $column($rule['column']);
            }
            $result[] = $rule;
        }

        return $result;
    }

    public function down(): void
    {
        // Os valores repassados ficam no destino e as colunas de origem continuam guardadas (arquivadas): nada se perde.
    }
};
