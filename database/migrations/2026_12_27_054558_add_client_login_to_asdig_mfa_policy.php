<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('asdig_mfa_policy', 'client_login')) {
            Schema::table('asdig_mfa_policy', function (Blueprint $table): void {
                $table->boolean('client_login')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('asdig_mfa_policy', 'client_login')) {
            Schema::table('asdig_mfa_policy', function (Blueprint $table): void {
                $table->dropColumn('client_login');
            });
        }
    }
};
