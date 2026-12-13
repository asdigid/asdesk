<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_follow_ups', function (Blueprint $table): void {
            $table->dateTime('due_at')->nullable();
            $table->index(['hosting_account_id', 'status', 'due_at'], 'mail_follow_ups_due_index');
        });
        Schema::table('mail_follow_up_events', function (Blueprint $table): void {
            $table->dateTime('due_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_follow_up_events', function (Blueprint $table): void {
            $table->dropColumn('due_at');
        });
        Schema::table('mail_follow_ups', function (Blueprint $table): void {
            $table->dropIndex('mail_follow_ups_due_index');
            $table->dropColumn('due_at');
        });
    }
};
