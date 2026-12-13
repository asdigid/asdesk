<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_settings_states', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->json('facts');
            $table->dateTime('checked_at');
        });
        Schema::create('server_settings_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('action', 24);
            $table->string('status', 24)->default('queued')->index();
            $table->string('stage', 24)->default('queued');
            $table->string('message', 512);
            $table->json('payload');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_settings_operations');
        Schema::dropIfExists('server_settings_states');
    }
};
