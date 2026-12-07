<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Visões salvas da tela Quadros: cada pessoa guarda os próprios filtros e o modo (Kanban ou lista) por quadro.
     */
    public function up(): void
    {
        Schema::create('task_saved_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('board', 20);
            $table->json('filters');
            $table->string('mode', 10)->default('board');
            $table->timestamps();

            $table->unique(['user_id', 'board', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_saved_views');
    }
};
