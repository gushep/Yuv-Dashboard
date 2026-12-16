<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permissão "Gerenciar visões padrão": cria, altera, renomeia, reordena e exclui as visões padrão (da equipe) da
     * tela Tarefas. Começa com quem administra os usuários (tela Usuários), que pode marcá-la nas demais pessoas.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_manage_default_views')->default(false)->after('can_use_mcp');
        });

        DB::table('users')->whereJsonContains('screens', 'users')->update(['can_manage_default_views' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('can_manage_default_views');
        });
    }
};
