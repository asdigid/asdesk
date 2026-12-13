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
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->foreignId('login_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('resellers', function (Blueprint $table): void {
            $table->boolean('login_enabled')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('login_user_id');
        });
        Schema::table('resellers', function (Blueprint $table): void {
            $table->dropColumn('login_enabled');
        });
    }
};
