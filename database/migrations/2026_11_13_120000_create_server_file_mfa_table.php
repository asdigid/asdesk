<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_file_mfa', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->text('secret');
            $table->text('recovery_hashes');
            $table->unsignedBigInteger('last_step');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_file_mfa');
    }
};
