<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Anexos das tasks e dos comentários, guardados no banco (os de produto e desenvolvimento somam cerca de 27 MB):
     * entram no backup do MySQL e não dependem de bucket.
     */
    public function up(): void
    {
        Schema::create('task_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_comment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('mime', 120);
            $table->unsignedInteger('size');
            $table->binary('data');
            $table->string('monday_asset_id', 32)->nullable()->unique();
            $table->timestamps();
        });
        // BLOB do MySQL guarda só 64 KB; o limite por arquivo é de 10 MB.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE task_attachments MODIFY data MEDIUMBLOB NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('task_attachments');
    }
};
