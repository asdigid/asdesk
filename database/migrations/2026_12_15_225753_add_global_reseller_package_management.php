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
            $table->boolean('reseller_package_management_enabled')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table) {
            $table->dropColumn('reseller_package_management_enabled');
        });
    }
};
