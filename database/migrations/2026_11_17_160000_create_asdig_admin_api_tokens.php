<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asdig_admin_api_tokens', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('created_by')->index();
            $table->string('name', 80);
            $table->char('digest', 64)->unique();
            $table->string('prefix', 16);
            $table->json('scopes');
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_admin_api_tokens');
    }
};
