<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asdig_admin_api_audit', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('token_id')->index();
            $table->unsignedBigInteger('actor_id');
            $table->string('event', 64);
            $table->unsignedSmallInteger('status')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_admin_api_audit');
    }
};
