<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('operation_resolutions', 'note')) {
            return;
        }

        Schema::table('operation_resolutions', function (Blueprint $table): void {
            $table->text('note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operation_resolutions', function (Blueprint $table): void {
            $table->dropColumn('note');
        });
    }
};
