<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosting_account_id')->constrained('hosting_accounts')->restrictOnDelete();
            $table->string('name', 253)->unique();
            $table->string('kind', 24)->default('subdomain');
            $table->string('status', 24)->default('queued')->index();
            $table->string('document_root', 512);
            $table->string('php_version', 3);
            $table->boolean('ssl_requested')->default(false);
            $table->string('ssl_status', 24)->default('not_requested');
            $table->string('dns_status', 24)->default('not_checked');
            $table->string('stage', 40)->default('queued');
            $table->string('message', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('certificate_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_domains');
    }
};
