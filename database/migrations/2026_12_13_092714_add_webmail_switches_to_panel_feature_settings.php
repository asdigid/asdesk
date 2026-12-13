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
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table) {
            $table->boolean('sogo_enabled')->default(true);
            $table->boolean('webmail_lite_enabled')->default(true);
            $table->boolean('snappymail_enabled')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table) {
            $table->dropColumn(['sogo_enabled', 'webmail_lite_enabled', 'snappymail_enabled']);
        });
    }
};
