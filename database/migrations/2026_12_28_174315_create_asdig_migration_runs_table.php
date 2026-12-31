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
        Schema::create('asdig_migration_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('asdig_migration_connection_id')->nullable()
                ->constrained('asdig_migration_connections')->nullOnDelete();
            $table->char('job_token', 32)->unique();
            $table->string('source_host', 253);
            $table->unsignedSmallInteger('source_port');
            $table->string('source_username', 32);
            $table->string('auth_method', 16);
            $table->string('fingerprint', 50);
            $table->json('selected_accounts');
            $table->json('package_mappings');
            $table->string('state', 32)->default('queued');
            $table->string('phase', 64)->nullable();
            $table->text('message')->nullable();
            $table->json('latest_status')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['created_by', 'asdig_migration_connection_id', 'created_at'], 'asdig_migration_runs_owner_source_created');
            $table->index(['created_by', 'state']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asdig_migration_runs');
    }
};
