<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_settings_operations', function (Blueprint $table) {
            $table->json('result')->nullable();
            $table->dateTime('started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('server_settings_operations', function (Blueprint $table) {
            $table->dropColumn(['result', 'started_at']);
        });
    }
};
