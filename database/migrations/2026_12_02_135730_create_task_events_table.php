<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Histórico próprio de cada task: quem mudou, quando, qual campo, valor anterior e novo. Substitui o log de
     * atividades do Monday para burndown, tempos, avisos e o histórico do card.
     */
    public function up(): void
    {
        Schema::create('task_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('field', 40);
            $table->json('from_value')->nullable();
            $table->json('to_value')->nullable();
            $table->string('source', 20)->default('metrics');
            $table->timestamp('occurred_at');
            $table->index(['task_id', 'occurred_at']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_events');
    }
};
