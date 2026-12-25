<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asdig_mfa_policy', function (Blueprint $table): void {
            $table->boolean('server_mode')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('asdig_mfa_policy', function (Blueprint $table): void {
            $table->dropColumn('server_mode');
        });
    }
};
