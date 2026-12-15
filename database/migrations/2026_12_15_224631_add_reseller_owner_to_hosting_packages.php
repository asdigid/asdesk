<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('hosting_packages', function (Blueprint $table) {
            $table->foreignId('owner_reseller_id')->nullable()->constrained('resellers')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hosting_packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('owner_reseller_id');
        });
    }
};
