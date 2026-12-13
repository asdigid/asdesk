<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asdig_panel_feature_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('mailing_lists_enabled');
            $table->boolean('apps_enabled');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_panel_feature_settings');
    }
};
