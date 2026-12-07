<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permissões por quadro de tasks (Funil, Backlog, Tarefas) e por ação, guardadas como as telas: uma lista por
     * quadro no próprio usuário. Vazio (null) segue o padrão do perfil: quem atualiza cards faz tudo, os demais veem e
     * comentam.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('board_permissions')->nullable()->after('can_use_mcp');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('board_permissions');
        });
    }
};
