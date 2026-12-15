<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->timestamp('escalated_at')->nullable();
        });
        Schema::table('support_messages', function (Blueprint $table): void {
            $table->boolean('internal')->default(false);
            $table->string('author_role', 16)->nullable();
            $table->foreignId('reseller_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('support_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reseller_id');
            $table->dropColumn(['internal', 'author_role']);
        });
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropColumn('escalated_at');
        });
    }
};
