<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['hosting_accounts', 'hosting_domains'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('setup_stage_times')->nullable();
                $table->timestamp('setup_finished_at')->nullable();
                $table->timestamp('setup_stopped_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['hosting_accounts', 'hosting_domains'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['setup_stage_times', 'setup_finished_at', 'setup_stopped_at']));
        }
    }
};
