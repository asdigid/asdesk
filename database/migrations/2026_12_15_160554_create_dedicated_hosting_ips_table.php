<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dedicated_hosting_ips', function (Blueprint $table): void {
            $table->id();
            $table->string('address', 15)->unique();
            $table->foreignId('reseller_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('hosting_account_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('reserved_by_operation')->nullable()->unique()->constrained('account_operations')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dedicated_hosting_ips');
    }
};
