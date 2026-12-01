<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Perfil da pessoa (cargo, telefone e foto), vínculo com a pessoa do Monday e preferências de notificação.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('job_title', 80)->nullable()->after('email');
            $table->string('phone', 30)->nullable()->after('job_title');
            $table->timestamp('avatar_updated_at')->nullable()->after('phone');
            $table->string('monday_user_id', 32)->nullable()->index()->after('avatar_updated_at');
            $table->string('monday_user_name')->nullable()->after('monday_user_id');
            $table->json('notification_settings')->nullable()->after('theme');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['monday_user_id']);
            $table->dropColumn(['job_title', 'phone', 'avatar_updated_at', 'monday_user_id', 'monday_user_name', 'notification_settings']);
        });
    }
};
