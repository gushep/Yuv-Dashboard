<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rastreamento de tempo das tasks: cada lançamento é um cronômetro (started_at até stopped_at) ou um lançamento
     * manual, com a duração em segundos. Lançamento sem stopped_at é o cronômetro que está rodando.
     */
    public function up(): void
    {
        Schema::create('task_time_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('stopped_at')->nullable();
            $table->unsignedInteger('seconds')->default(0);
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['task_id', 'started_at']);
            $table->index(['user_id', 'stopped_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_time_entries');
    }
};
