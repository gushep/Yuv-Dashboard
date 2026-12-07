<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BOARDS_SCREEN = 'quadros';

    /**
     * Quem já enxerga a tela Tarefas passa a enxergar também a tela Quadros (Kanban das tasks do Metrics), que depende
     * dela.
     */
    public function up(): void
    {
        $this->eachUser(fn (array $screens): array => in_array('raw', $screens, true)
            ? array_values(array_unique([...$screens, self::BOARDS_SCREEN]))
            : $screens);
    }

    public function down(): void
    {
        $this->eachUser(fn (array $screens): array => array_values(array_diff($screens, [self::BOARDS_SCREEN])));
    }

    /** @param  callable(list<string>): list<string>  $change */
    private function eachUser(callable $change): void
    {
        DB::table('users')->whereNotNull('screens')->orderBy('id')->each(function (object $user) use ($change): void {
            $screens = json_decode($user->screens, true) ?: [];
            $changed = $change($screens);
            if ($changed !== $screens) {
                DB::table('users')->where('id', $user->id)->update(['screens' => json_encode($changed)]);
            }
        });
    }
};
