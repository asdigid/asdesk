<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dns_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 253)->unique();
            $table->char('revision', 64)->nullable();
            $table->json('records')->nullable();
            $table->boolean('editable')->default(false);
            $table->string('message', 512);
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('dns_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dns_zone_id')->constrained('dns_zones')->restrictOnDelete();
            $table->string('zone_name', 253);
            $table->string('action', 16);
            $table->string('status', 24)->default('queued')->index();
            $table->string('stage', 24)->default('queued');
            $table->string('message', 512);
            $table->json('payload');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_operations');
        Schema::dropIfExists('dns_zones');
    }
};
