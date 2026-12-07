<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Os anexos das tasks passam a ficar no bucket (`path`); `data` fica só nos anexos gravados antes.
     */
    public function up(): void
    {
        Schema::table('task_attachments', function (Blueprint $table) {
            $table->string('path')->nullable()->after('size');
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE task_attachments MODIFY data MEDIUMBLOB NULL');

            return;
        }
        Schema::table('task_attachments', function (Blueprint $table) {
            $table->binary('data')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('task_attachments', function (Blueprint $table) {
            $table->dropColumn('path');
        });
    }
};
