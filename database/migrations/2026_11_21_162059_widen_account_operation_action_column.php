<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_operations', function (Blueprint $table): void {
            $table->string('action', 64)->change();
        });
    }

    public function down(): void
    {
        // Keep the wider column so rollback cannot truncate recorded operation names.
    }
};
