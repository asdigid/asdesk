<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosting_account_id')->nullable()->constrained('hosting_accounts')->nullOnDelete();
            $table->string('account_username', 16);
            $table->string('action', 16);
            $table->json('payload');
            $table->string('status', 16)->default('queued');
            $table->string('stage', 32)->default('queued');
            $table->text('message')->nullable();
            $table->foreignId('requested_by')->constrained('users');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
            $table->index(['hosting_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_operations');
    }
};
