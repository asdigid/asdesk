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
        Schema::table('asdig_mfa_policy', function (Blueprint $table): void {
            $table->boolean('client_authenticator_enabled')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('asdig_mfa_policy', function (Blueprint $table): void {
            $table->dropColumn('client_authenticator_enabled');
        });
    }
};
