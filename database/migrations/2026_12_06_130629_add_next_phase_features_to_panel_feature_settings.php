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
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->boolean('billing_enabled')->default(false);
            $table->boolean('script_installer_enabled')->default(false);
            $table->boolean('site_builder_enabled')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->dropColumn(['billing_enabled', 'script_installer_enabled', 'site_builder_enabled']);
        });
    }
};
