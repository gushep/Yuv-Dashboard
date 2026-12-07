<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tasks de todos os quadros (Funil de Demandas, Backlog e Tarefas), com os campos que o card do Monday tem hoje.
     * demand_id liga a task à demanda de origem (o fluxo Funil → Backlog → Sprint). monday_item_id guarda o card de
     * origem para a importação, os links antigos e o espelho durante a transição.
     */
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->string('monday_item_id', 32)->nullable()->unique();
            $table->string('board', 20)->index();
            $table->string('name', 500);
            $table->string('status', 80)->nullable()->index();
            $table->string('type', 80)->nullable();
            $table->string('priority', 80)->nullable();
            $table->string('planned', 80)->nullable();
            $table->decimal('estimate_hours', 8, 2)->nullable();
            $table->decimal('real_hours', 8, 2)->nullable();
            $table->boolean('production_bug')->default(false);
            $table->boolean('rework')->default(false);
            $table->boolean('new_feature')->default(false);
            $table->string('client')->nullable();
            $table->longText('description')->nullable();
            $table->longText('requirements')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('completed_on')->nullable();
            $table->foreignId('epic_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('demand_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('monday_people')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
