<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Comentários (updates) dos cards do Monday, copiados a cada atualização para avisar os envolvidos e montar o
     * resumo diário. O log de atividades do Monday não traz os comentários.
     */
    public function up(): void
    {
        Schema::create('monday_item_comments', function (Blueprint $table) {
            $table->id();
            $table->string('monday_update_id', 32)->unique();
            $table->string('board_id', 32);
            $table->string('item_id', 32)->index();
            $table->string('creator_id', 32)->nullable();
            $table->string('author_name')->nullable();
            $table->text('body');
            $table->json('mentions')->nullable();
            $table->timestamp('posted_at')->index();
            $table->timestamp('notified_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monday_item_comments');
    }
};
