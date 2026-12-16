<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Ações sobre as tasks, na ordem de app/TaskAction.php (copiadas para a migration não depender do código). */
    private const ACTIONS = ['view', 'create', 'edit', 'move', 'archive', 'delete', 'comment'];

    /** Quadros que existiam nas permissões antigas. */
    private const BOARDS = ['funil', 'backlog', 'tarefas'];

    /**
     * O Metrics passou a ser um quadro único: as permissões de task viram uma lista só por pessoa (task_permissions).
     * Quem tinha permissões próprias por quadro fica com a soma das ações de todos os quadros, para ninguém perder
     * acesso; quem não tinha nada salvo (null) continua no padrão do perfil. A coluna board_permissions fica intacta
     * até o conceito de quadro sair de vez. Rodar de novo não muda nada: só preenche quem ainda está sem a lista.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'task_permissions')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('task_permissions')->nullable()->after('board_permissions');
            });
        }

        DB::table('users')->whereNotNull('board_permissions')->whereNull('task_permissions')
            ->eachById(function (object $user): void {
                DB::table('users')->where('id', $user->id)->update(['task_permissions' => json_encode($this->union($user->board_permissions))]);
            });
    }

    /**
     * Volta para as permissões por quadro sem perder o que mudou depois: quem teve a lista alterada recebe a mesma
     * lista nos três quadros (ou o padrão do perfil, se voltou a ele); quem não mudou mantém o que tinha por quadro.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('users', 'task_permissions')) {
            return;
        }

        DB::table('users')->eachById(function (object $user): void {
            $current = $user->task_permissions === null ? null : $this->normalize((array) json_decode($user->task_permissions, true));
            $migrated = $user->board_permissions === null ? null : $this->union($user->board_permissions);
            if ($current === $migrated) {
                return;
            }
            DB::table('users')->where('id', $user->id)->update([
                'board_permissions' => $current === null ? null : json_encode(array_fill_keys(self::BOARDS, $current)),
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('task_permissions');
        });
    }

    /**
     * Soma das ações de todos os quadros, normalizada.
     *
     * @return list<string>
     */
    private function union(string $boardPermissions): array
    {
        $chosen = [];
        foreach ((array) json_decode($boardPermissions, true) as $actions) {
            $chosen = [...$chosen, ...(array) $actions];
        }

        return $this->normalize($chosen);
    }

    /**
     * Só ações conhecidas, sem repetir, na ordem padrão e com "ver" quando houver qualquer outra.
     *
     * @param  array<int, mixed>  $actions
     * @return list<string>
     */
    private function normalize(array $actions): array
    {
        $normalized = array_values(array_filter(self::ACTIONS, fn (string $action): bool => in_array($action, $actions, true)));
        if ($normalized !== [] && ! in_array('view', $normalized, true)) {
            array_unshift($normalized, 'view');
        }

        return $normalized;
    }
};
