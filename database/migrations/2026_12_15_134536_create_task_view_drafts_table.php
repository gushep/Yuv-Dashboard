<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajustes não salvos de uma visão (filtros, colunas, agrupamento, ordenação e modo), um por pessoa e visão. Ficam só
     * para a pessoa e não mudam a visão de todos; somem com a visão ou com a pessoa.
     */
    public function up(): void
    {
        Schema::create('task_view_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_saved_view_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 10)->default('list');
            $table->json('config');
            $table->timestamps();

            $table->unique(['user_id', 'task_saved_view_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_view_drafts');
    }
};
