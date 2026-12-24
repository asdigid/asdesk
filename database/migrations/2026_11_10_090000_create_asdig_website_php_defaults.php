<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asdig_website_php_defaults', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('version', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_website_php_defaults');
    }
};
