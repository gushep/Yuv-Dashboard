<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Correspondência salva entre as opções de dois quadros (ex.: status "Em andamento" de Tarefas vira "Em análise" no
     * Backlog), usada na prévia e ao mover tasks de um quadro para o outro. `to_value` vazio limpa o campo no destino.
     * `field` é um campo fixo (status, type, priority, planned) ou uma coluna personalizada (`custom:<chave na origem>`).
     */
    public function up(): void
    {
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

    public function down(): void
    {
        Schema::dropIfExists('board_field_mappings');
    }
};
