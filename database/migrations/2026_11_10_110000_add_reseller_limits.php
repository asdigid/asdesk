<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resellers', function (Blueprint $table): void {
            $table->unsignedInteger('account_limit')->default(0);
            $table->unsignedInteger('disk_quota_mb')->default(0);
            $table->unsignedInteger('bandwidth_limit_gb')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('resellers', function (Blueprint $table): void {
            $table->dropColumn(['account_limit', 'disk_quota_mb', 'bandwidth_limit_gb']);
        });
    }
};
