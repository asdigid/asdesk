<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_server_states', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->boolean('verified')->default(false);
            $table->string('status', 40)->default('not_checked');
            $table->string('message', 512);
            $table->json('facts')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('mail_resources', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->string('name', 320)->collation(DB::getDriverName() === 'sqlite' ? 'BINARY' : 'utf8mb4_bin');
            $table->unique(['kind', 'name']);
            $table->unsignedBigInteger('hosting_account_id')->nullable()->index();
            $table->boolean('managed')->default(false);
            $table->boolean('present')->default(true);
            $table->string('status', 32);
            $table->unsignedBigInteger('quota_bytes')->default(0);
            $table->json('details')->nullable();
            $table->timestamps();
        });
        Schema::create('mail_operations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hosting_account_id')->nullable()->index();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->string('status', 24)->default('queued')->index();
            $table->string('stage', 24)->default('queued');
            $table->string('message', 512);
            $table->json('payload');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_operations');
        Schema::dropIfExists('mail_resources');
        Schema::dropIfExists('mail_server_states');
    }
};
