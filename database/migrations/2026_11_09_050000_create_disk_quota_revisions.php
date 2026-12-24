<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disk_quota_revisions', function (Blueprint $table): void {
            $table->id();
            $table->string('mount_point', 512);
            $table->string('device', 512);
            $table->string('filesystem', 16);
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disk_quota_revisions');
    }
};
