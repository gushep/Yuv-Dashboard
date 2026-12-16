<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Os mapeamentos de opções entre quadros só serviam ao mover entre quadros, que saiu com a lista única de Tarefas.
     */
    public function up(): void
    {
        Schema::dropIfExists('board_field_mappings');
    }

    public function down(): void
    {
        if (Schema::hasTable('board_field_mappings')) {
            return;
        }
        Schema::create('board_field_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('from_board', 20);
            $table->string('to_board', 20);
            $table->string('field', 120);
            $table->string('from_value', 80);
            $table->string('to_value', 80)->nullable();
            $table->timestamps();
            $table->unique(['from_board', 'to_board', 'field', 'from_value']);
        });
    }
};
