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
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('linux_hosting_account_id')->nullable()->unique()
                ->constrained('hosting_accounts')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropForeign(['linux_hosting_account_id']);
                $table->dropUnique(['linux_hosting_account_id']);
                $table->dropColumn('linux_hosting_account_id');
            });
        });
    }
};
