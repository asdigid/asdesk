<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('documentation_guide_edits', function (Blueprint $table): void {
            $table->string('guide_key', 64)->primary();
            $table->string('title', 120);
            $table->string('summary', 350);
            $table->mediumText('body');
            $table->string('destination', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentation_guide_edits');
    }
};
