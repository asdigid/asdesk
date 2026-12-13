<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asdig_general_settings_revisions', function (Blueprint $table): void {
            $table->json('database_engines')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('asdig_general_settings_revisions', function (Blueprint $table): void {
            $table->dropColumn('database_engines');
        });
    }
};
