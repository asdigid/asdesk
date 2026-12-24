<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosting_domain_id')->nullable()->constrained('hosting_domains')->nullOnDelete();
            $table->string('domain_name', 253);
            $table->string('action', 24);
            $table->string('status', 24)->default('queued')->index();
            $table->string('stage', 40)->default('queued');
            $table->string('message', 500)->nullable();
            $table->json('payload');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_operations');
    }
};
