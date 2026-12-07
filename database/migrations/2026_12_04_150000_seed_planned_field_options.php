<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Rótulos da coluna Planejada do quadro Tarefas do Monday, na ordem dele (os mesmos que a importação trouxe).
     *
     * @var list<string>
     */
    private const LABELS = ['Planejada', 'Não Planejado'];

    /**
     * Variações já gravadas nas tasks (sem acento e minúsculas) e o rótulo oficial de cada uma.
     *
     * @var array<string, string>
     */
    private const VARIANTS = [
        'planejada' => 'Planejada',
        'planejado' => 'Planejada',
        'nao planejado' => 'Não Planejado',
        'nao planejada' => 'Não Planejado',
    ];

    /**
     * O campo Planejada do quadro Tarefas ganha as opções do Monday (antes era texto livre) e os valores das tasks escritos
     * de outro jeito passam para o rótulo oficial. Roda de novo sem duplicar: só cria a opção que ainda não existe e não
     * mexe em cor ou ordem já ajustadas nas Configurações. A correção dos valores não gera histórico nem espelho.
     */
    public function up(): void
    {
        $now = now();
        foreach (self::LABELS as $position => $label) {
            $exists = DB::table('task_field_options')->where('field', 'planned')->where('board', 'tarefas')->where('label', $label)->exists();
            if ($exists) {
                continue;
            }
            DB::table('task_field_options')->insert([
                'field' => 'planned', 'board' => 'tarefas', 'label' => $label, 'color' => null, 'position' => $position,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach (DB::table('tasks')->whereNotNull('planned')->distinct()->pluck('planned') as $value) {
            $official = self::VARIANTS[mb_strtolower(trim(Str::ascii((string) $value)))] ?? null;
            if ($official !== null && $official !== $value) {
                DB::table('tasks')->where('planned', $value)->update(['planned' => $official]);
            }
        }
    }

    /**
     * Tira só as opções criadas aqui; os valores corrigidos das tasks ficam.
     */
    public function down(): void
    {
        DB::table('task_field_options')->where('field', 'planned')->where('board', 'tarefas')->whereIn('label', self::LABELS)->delete();
    }
};
