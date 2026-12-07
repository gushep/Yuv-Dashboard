<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Visões viram abas do quadro, como no Monday: "shared" = aba compartilhada (todos do quadro veem; quem edita o
     * quadro cria e altera), "position" = ordem das abas e "config" = filtro avançado, colunas ocultas, agrupamento,
     * ordenação e grupos vazios. As visões pessoais que já existem continuam iguais.
     */
    public function up(): void
    {
        Schema::table('task_saved_views', function (Blueprint $table) {
            $table->boolean('shared')->default(false)->after('board');
            $table->unsignedInteger('position')->default(0)->after('shared');
            $table->json('config')->nullable()->after('filters');

            $table->index(['board', 'shared', 'position']);
        });
    }

    public function down(): void
    {
        Schema::table('task_saved_views', function (Blueprint $table) {
            $table->dropIndex(['board', 'shared', 'position']);
            $table->dropColumn(['shared', 'position', 'config']);
        });
    }
};
