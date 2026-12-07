<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BOARDS_SCREEN = 'quadros';

    private const TASKS_SCREEN = 'raw';

    /**
     * A tela Quadros virou a própria tela Tarefas: quem tinha Quadros passa a ter Tarefas, e o valor antigo sai da lista
     * de telas (ele não existe mais em App\Screen).
     */
    public function up(): void
    {
        DB::table('users')->whereNotNull('screens')->orderBy('id')->each(function (object $user): void {
            $screens = json_decode($user->screens, true) ?: [];
            if (! in_array(self::BOARDS_SCREEN, $screens, true)) {
                return;
            }
            $changed = array_values(array_unique([...array_diff($screens, [self::BOARDS_SCREEN]), self::TASKS_SCREEN]));
            DB::table('users')->where('id', $user->id)->update(['screens' => json_encode($changed)]);
        });
    }

    /**
     * Não há volta: a tela Quadros não existe mais no código, e devolver o valor quebraria a leitura das telas.
     */
    public function down(): void {}
};
