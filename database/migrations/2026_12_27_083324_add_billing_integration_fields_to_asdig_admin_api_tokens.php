<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('asdig_admin_api_tokens', function (Blueprint $table): void {
            $table->string('integration_profile', 24)->default('custom')->after('name');
            $table->json('allowed_ips')->nullable()->after('scopes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('asdig_admin_api_tokens', function (Blueprint $table): void {
            $table->dropColumn(['integration_profile', 'allowed_ips']);
        });
    }
};
