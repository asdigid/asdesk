<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sql_databases', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->collation(DB::getDriverName() === 'sqlite' ? 'BINARY' : 'utf8mb4_bin')->unique();
            $table->boolean('managed')->default(false);
            $table->foreignId('hosting_account_id')->nullable()->constrained('hosting_accounts')->restrictOnDelete();
            $table->unsignedBigInteger('bytes_used')->default(0);
            $table->unsignedInteger('table_count')->default(0);
            $table->boolean('present')->default(true);
            $table->string('message', 512);
            $table->timestamps();
        });
        Schema::create('sql_users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->collation(DB::getDriverName() === 'sqlite' ? 'BINARY' : 'utf8mb4_bin');
            $table->string('host', 255)->collation(DB::getDriverName() === 'sqlite' ? 'BINARY' : 'utf8mb4_bin');
            $table->unique(['name', 'host']);
            $table->boolean('managed')->default(false);
            $table->foreignId('hosting_account_id')->nullable()->constrained('hosting_accounts')->restrictOnDelete();
            $table->json('grants')->nullable();
            $table->boolean('present')->default(true);
            $table->string('message', 512);
            $table->timestamps();
        });
        Schema::create('sql_operations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hosting_account_id')->index();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->string('status', 24)->default('queued')->index();
            $table->string('stage', 24)->default('queued');
            $table->string('message', 512);
            $table->json('payload');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sql_operations');
        Schema::dropIfExists('sql_users');
        Schema::dropIfExists('sql_databases');
    }
};
