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
        Schema::create('asdig_admin_api_migration_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('token_id')->constrained('asdig_admin_api_tokens')->cascadeOnDelete();
            $table->char('job_id', 32)->unique();
            $table->string('operation', 16);
            $table->unsignedBigInteger('account_id')->nullable();
            $table->char('parent_job_id', 32)->nullable();
            $table->string('state', 64)->default('submitted');
            $table->dateTime('last_polled_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['token_id', 'created_at']);
            $table->index('parent_job_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asdig_admin_api_migration_jobs');
    }
};
