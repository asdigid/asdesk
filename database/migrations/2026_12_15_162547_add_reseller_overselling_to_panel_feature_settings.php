<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->boolean('reseller_overselling_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->dropColumn('reseller_overselling_enabled');
        });
    }
};
