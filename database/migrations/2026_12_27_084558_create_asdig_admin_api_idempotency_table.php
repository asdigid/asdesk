<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asdig_admin_api_idempotency', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('token_id')->constrained('asdig_admin_api_tokens')->cascadeOnDelete();
            $table->char('key_digest', 64);
            $table->char('request_digest', 64);
            $table->json('response_body')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->dateTime('expires_at')->index();
            $table->dateTime('created_at');
            $table->unique(['token_id', 'key_digest']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_admin_api_idempotency');
    }
};
