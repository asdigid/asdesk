<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_resolutions', function (Blueprint $table): void {
            $table->string('module', 24);
            $table->unsignedBigInteger('operation_id');
            $table->unsignedBigInteger('resolved_by');
            $table->timestamp('resolved_at');
            $table->primary(['module', 'operation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_resolutions');
    }
};
