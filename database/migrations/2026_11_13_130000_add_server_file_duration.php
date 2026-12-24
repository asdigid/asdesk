<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_file_mfa', function (Blueprint $table): void {
            $table->unsignedTinyInteger('duration_minutes')->default(10);
        });
    }

    public function down(): void
    {
        Schema::table('server_file_mfa', function (Blueprint $table): void {
            $table->dropColumn('duration_minutes');
        });
    }
};
