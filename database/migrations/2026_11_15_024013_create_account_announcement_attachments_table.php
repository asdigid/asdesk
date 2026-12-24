<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_announcement_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_announcement_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('preview_token', 48)->nullable()->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->string('name', 180);
            $table->string('mime', 80);
            $table->longText('content');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_announcement_attachments');
    }
};
