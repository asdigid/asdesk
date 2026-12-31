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
        Schema::create('asdig_migration_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('display_name', 300);
            $table->string('host', 253);
            $table->unsignedSmallInteger('port')->default(22);
            $table->string('username', 32);
            $table->string('auth_method', 16);
            $table->string('identity', 64)->nullable();
            $table->string('fingerprint', 50);
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamps();
            $table->unique(['created_by', 'host', 'port', 'username']);
            $table->index(['created_by', 'last_connected_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asdig_migration_connections');
    }
};
