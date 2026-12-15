<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->json('reseller_navigation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->dropColumn('reseller_navigation');
        });
    }
};
