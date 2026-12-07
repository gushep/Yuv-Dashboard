<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quem pediu a demanda: os formulários públicos são enviados sem login, então created_by fica vazio e o nome e o
     * e-mail do solicitante ficam na própria task (o Funil do Monday já tem a coluna "Nome solicitante"). O e-mail permite
     * responder a quem abriu o pedido.
     */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('requester_name', 120)->nullable()->after('created_by');
            $table->string('requester_email')->nullable()->after('requester_name');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['requester_name', 'requester_email']);
        });
    }
};
