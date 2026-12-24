<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentation_guide_files', function (Blueprint $table): void {
            $table->id();
            $table->string('guide_key', 64);
            $table->string('audience', 6);
            $table->string('name', 180);
            $table->mediumText('content');
            $table->index(['audience', 'guide_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentation_guide_files');
    }
};
