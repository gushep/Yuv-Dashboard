<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marca de quando a mudança já virou notificação para as pessoas, separada do notified_at do canal do Bombeiro.
     * O que já estava no banco conta como avisado: só as mudanças novas geram notificação.
     */
    public function up(): void
    {
        Schema::table('monday_activity_events', function (Blueprint $table) {
            $table->timestamp('user_notified_at')->nullable()->index()->after('notified_at');
        });
        DB::table('monday_activity_events')->update(['user_notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('monday_activity_events', function (Blueprint $table) {
            $table->dropIndex(['user_notified_at']);
            $table->dropColumn('user_notified_at');
        });
    }
};
