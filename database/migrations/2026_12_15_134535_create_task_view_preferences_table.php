<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Preferências de cada pessoa na tela Tarefas, guardadas no servidor para valer em qualquer computador: a visão que
     * abre sempre (escolhida em "Abrir sempre nesta visão") e a última visão usada. Visão excluída zera a referência.
     */
    public function up(): void
    {
        Schema::create('task_view_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('default_view_id')->nullable()->constrained('task_saved_views')->nullOnDelete();
            $table->foreignId('last_view_id')->nullable()->constrained('task_saved_views')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_view_preferences');
    }
};
