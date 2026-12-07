<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Com as tasks próprias (METRICS_TASKS_SOURCE=metrics), a responsabilidade da Daily guarda também a task do Metrics:
     * item_id continua com o id do card no Monday que a task espelha (ou o id da task, sem espelho), como o MCP grava.
     */
    public function up(): void
    {
        Schema::table('daily_actions', function (Blueprint $table) {
            $table->foreignId('task_id')->nullable()->after('item_url')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('daily_actions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('task_id');
        });
    }
};
