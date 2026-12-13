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
            $table->boolean('git_manager_enabled')->default(false);
            $table->boolean('streaming_services_enabled')->default(false);
            $table->boolean('plugin_manager_enabled')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->dropColumn(['git_manager_enabled', 'streaming_services_enabled', 'plugin_manager_enabled']);
        });
    }
};
