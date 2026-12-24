<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentation_guide_edits', function (Blueprint $table): void {
            $table->string('audience', 6)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('documentation_guide_edits', function (Blueprint $table): void {
            $table->dropIndex(['audience']);
            $table->dropColumn('audience');
        });
    }
};
