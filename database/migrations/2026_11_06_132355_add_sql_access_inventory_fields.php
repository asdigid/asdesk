<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sql_databases', function (Blueprint $table) {
            $table->json('access_users')->nullable();
            $table->unsignedInteger('access_count')->default(0);
        });
        Schema::table('sql_users', function (Blueprint $table) {
            $table->unsignedInteger('connections')->default(0);
            $table->unsignedInteger('database_count')->default(0);
            $table->boolean('access_verified')->default(false);
            $table->string('access_warning', 512)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sql_databases', fn (Blueprint $table) => $table->dropColumn(['access_users', 'access_count']));
        Schema::table('sql_users', fn (Blueprint $table) => $table->dropColumn(['connections', 'database_count', 'access_verified', 'access_warning']));
    }
};
