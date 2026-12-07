<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprints de cada task: uma task que atravessa sprints fica ligada a cada uma, como na coluna Sprint do Monday.
     */
    public function up(): void
    {
        Schema::create('sprint_task', function (Blueprint $table) {
            $table->foreignId('sprint_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->primary(['sprint_id', 'task_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sprint_task');
    }
};
