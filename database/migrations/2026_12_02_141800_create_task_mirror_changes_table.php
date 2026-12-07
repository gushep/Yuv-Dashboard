<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pendências do espelho Metrics → Monday durante a transição: o que falta levar ao card (criar, campos alterados,
     * arquivar, comentário). A linha sai quando o Monday confirma; a que falhou guarda o erro e as tentativas, para
     * conferência e para o metrics:mirror-retry reenviar.
     */
    public function up(): void
    {
        Schema::create('task_mirror_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_comment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('action', 20);
            $table->json('fields')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_mirror_changes');
    }
};
