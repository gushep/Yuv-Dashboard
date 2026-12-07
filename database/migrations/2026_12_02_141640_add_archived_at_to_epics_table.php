<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Arquivar um épico tira ele do roadmap sem perder o vínculo com as tasks; excluir desvincula as tasks.
     */
    public function up(): void
    {
        Schema::table('epics', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('ends_on');
        });
    }

    public function down(): void
    {
        Schema::table('epics', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
