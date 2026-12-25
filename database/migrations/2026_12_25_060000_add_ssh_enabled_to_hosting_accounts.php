<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hosting_accounts', 'ssh_enabled')) {
            Schema::table('hosting_accounts', function (Blueprint $table): void {
                $table->boolean('ssh_enabled')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hosting_accounts', 'ssh_enabled')) {
            Schema::table('hosting_accounts', function (Blueprint $table): void {
                $table->dropColumn('ssh_enabled');
            });
        }
    }
};
