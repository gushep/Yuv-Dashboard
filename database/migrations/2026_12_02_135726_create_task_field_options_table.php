<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Opções configuráveis dos campos das tasks (status, tipo, prioridade, planejada), por quadro quando o quadro tem as
     * suas (o Funil tem status próprios). Substituem os rótulos das colunas do Monday.
     */
    public function up(): void
    {
        Schema::create('task_field_options', function (Blueprint $table) {
            $table->id();
            $table->string('field', 20);
            $table->string('board', 20)->nullable();
            $table->string('label', 80);
            $table->string('color', 20)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['field', 'board', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_field_options');
    }
};
