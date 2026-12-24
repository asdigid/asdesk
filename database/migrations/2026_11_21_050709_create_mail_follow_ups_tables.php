<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_follow_ups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hosting_account_id')->constrained()->cascadeOnDelete();
            $table->string('message_key', 64)->unique();
            $table->string('mailbox', 254);
            $table->string('folder', 50);
            $table->string('message_uid', 20);
            $table->string('subject', 500);
            $table->string('sender', 500);
            $table->string('status', 20)->default('needs_action');
            $table->string('assignee', 254)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['hosting_account_id', 'status']);
        });
        Schema::create('mail_follow_up_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('follow_up_id')->constrained('mail_follow_ups')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20);
            $table->string('assignee', 254)->nullable();
            $table->text('note');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_follow_up_events');
        Schema::dropIfExists('mail_follow_ups');
    }
};
