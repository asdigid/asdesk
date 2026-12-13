<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('resellers', function (Blueprint $table): void {
            $table->foreignId('reseller_package_id')->nullable()->constrained('reseller_presets')->nullOnDelete();
            $table->json('package_limits')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedTinyInteger('usage_warning_percent')->default(80);
            $table->boolean('usage_admission_guard')->default(false);
        });
        Schema::create('reseller_usage_samples', function (Blueprint $table): void {
            $table->foreignId('hosting_account_id')->constrained()->cascadeOnDelete();
            $table->string('metric', 12);
            $table->string('period', 7);
            $table->unsignedBigInteger('bytes');
            $table->timestamp('measured_at');
            $table->primary(['hosting_account_id', 'metric', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_usage_samples');
        Schema::table('resellers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reseller_package_id');
            $table->dropColumn(['package_limits', 'archived_at', 'usage_warning_percent', 'usage_admission_guard']);
        });
    }
};
