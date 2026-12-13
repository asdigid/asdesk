<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asdig_backup_schedule', function (Blueprint $table): void {
            $table->boolean('prune_local')->default(false);
        });
        Schema::create('asdig_backup_schedule_tiers', function (Blueprint $table): void {
            $table->string('frequency', 8)->primary();
            $table->boolean('enabled')->default(false);
            $table->unsignedTinyInteger('day')->default(1);
            $table->string('run_time', 5)->default('02:00');
            $table->unsignedTinyInteger('keep');
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->text('last_result')->nullable();
        });
        Schema::create('asdig_scheduled_backup_copies', function (Blueprint $table): void {
            $table->foreignId('account_operation_id')->constrained('account_operations')->cascadeOnDelete();
            $table->string('frequency', 8);
            $table->primary(['account_operation_id', 'frequency']);
        });

        $legacy = DB::table('asdig_backup_schedule')->find(1);
        foreach (['daily' => [1, 7], 'weekly' => [6, 4], 'monthly' => [1, 3]] as $frequency => [$day, $keep]) {
            $row = ['frequency' => $frequency, 'day' => $day, 'keep' => $keep];
            if ($legacy->frequency === $frequency) {
                $row += [
                    'enabled' => $legacy->enabled, 'run_time' => $legacy->run_time,
                    'next_run_at' => $legacy->next_run_at, 'last_run_at' => $legacy->last_run_at, 'last_result' => $legacy->last_result,
                ];
                if ($frequency === 'weekly' && $legacy->enabled) {
                    $row['day'] = 1;
                }
            }
            DB::table('asdig_backup_schedule_tiers')->insert($row);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_scheduled_backup_copies');
        Schema::dropIfExists('asdig_backup_schedule_tiers');
        Schema::table('asdig_backup_schedule', function (Blueprint $table): void {
            $table->dropColumn('prune_local');
        });
    }
};
