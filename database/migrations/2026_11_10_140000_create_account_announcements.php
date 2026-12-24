<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('account_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('preview_token', 48)->unique();
            $table->string('subject', 180);
            $table->text('message');
            $table->timestamp('created_at');
        });
        Schema::create('account_announcement_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_announcement_id')->constrained()->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('status', 16)->default('queued')->index();
            $table->timestamp('updated_at');
            $table->unique(['account_announcement_id', 'email'], 'account_announcement_email_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_announcement_recipients');
        Schema::dropIfExists('account_announcements');
    }
};
