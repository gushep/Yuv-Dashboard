<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Automações por quadro, como as do Monday ("quando X, se Y, faça Z"), e o registro de cada execução numa task.
     */
    public function up(): void
    {
        Schema::create('board_automations', function (Blueprint $table) {
            $table->id();
            $table->string('board', 20);
            $table->string('name', 120);
            $table->boolean('enabled')->default(true);
            $table->json('trigger');
            $table->json('conditions');
            $table->json('actions');
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('runs_count')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['board', 'enabled', 'position']);
        });

        Schema::create('task_automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('board_automations')->cascadeOnDelete();
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->string('status', 10);
            $table->string('message', 500)->nullable();
            $table->timestamp('ran_at');

            $table->index(['automation_id', 'ran_at']);
            $table->index(['automation_id', 'task_id', 'ran_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_automation_runs');
        Schema::dropIfExists('board_automations');
    }
};
