<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Regra desde 14/12/2026: task com sprint não fica com a Planejada vazia. As tasks antigas nessa situação (vindas da
 * importação do Monday) passam a "Não Planejado", com o rótulo das opções do quadro; sem opções no quadro, o rótulo
 * padrão. Cada mudança entra no histórico da task. Pode rodar de novo: só toca quem ainda está vazio.
 */
return new class extends Migration
{
    private const UNPLANNED = 'Não Planejado';

    public function up(): void
    {
        $tasks = DB::table('tasks')
            ->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('planned')->orWhere('planned', ''))
            ->whereExists(fn ($query) => $query->select(DB::raw(1))->from('sprint_task')->whereColumn('sprint_task.task_id', 'tasks.id'))
            ->get(['id', 'board']);

        foreach ($tasks->groupBy('board') as $board => $boardTasks) {
            $label = $this->unplannedLabel((string) $board);
            if ($label === null) {
                continue;
            }
            foreach ($boardTasks->pluck('id')->chunk(500) as $ids) {
                DB::table('tasks')->whereIn('id', $ids)->update(['planned' => $label, 'updated_at' => now()]);
                DB::table('task_events')->insert($ids->map(fn (int $id): array => [
                    'task_id' => $id, 'user_id' => null, 'field' => 'planned', 'from_value' => null,
                    'to_value' => json_encode($label, JSON_UNESCAPED_UNICODE), 'source' => 'metrics', 'occurred_at' => now(),
                ])->values()->all());
            }
        }
    }

    /** "Não Planejado" como está nas opções do quadro; sem opções, o padrão; com opções e nenhum equivalente, null. */
    private function unplannedLabel(string $board): ?string
    {
        $labels = DB::table('task_field_options')->where('field', 'planned')->where('board', $board)->pluck('label');
        if ($labels->isEmpty()) {
            return self::UNPLANNED;
        }

        return $labels->first(function (string $label): bool {
            $normalized = strtr(mb_strtolower(trim($label)), ['ã' => 'a', 'á' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e']);

            return str_starts_with($normalized, 'nao planejad');
        });
    }

    public function down(): void
    {
        // O valor fica: voltar a deixar vazio quebraria a regra de que task com sprint tem a Planejada preenchida.
    }
};
