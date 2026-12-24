<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('client_totp_secret')->nullable();
            $table->text('client_recovery_codes')->nullable();
            $table->unsignedBigInteger('client_totp_last_step')->nullable();
        });
        Schema::create('client_login_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_login_events');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['client_totp_secret', 'client_recovery_codes', 'client_totp_last_step']);
        });
    }
};
