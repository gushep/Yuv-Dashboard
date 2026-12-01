<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fotos de perfil, guardadas no próprio banco (são poucas e pequenas): não dependem de bucket nem do disco do
     * container, e entram no backup do MySQL.
     */
    public function up(): void
    {
        Schema::create('user_avatars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('mime', 40);
            $table->binary('data');
            $table->timestamps();
        });
        // BLOB do MySQL guarda só 64 KB; a foto pode chegar a 2 MB.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE user_avatars MODIFY data MEDIUMBLOB NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_avatars');
    }
};
