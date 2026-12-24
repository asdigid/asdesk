<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asdig_backup_schedule', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->string('frequency', 8)->default('daily');
            $table->string('run_time', 5)->default('02:00');
            $table->json('account_ids');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->text('last_result')->nullable();
        });

        DB::table('asdig_backup_schedule')->insert(['id' => 1, 'account_ids' => '[]']);
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_backup_schedule');
    }
};
