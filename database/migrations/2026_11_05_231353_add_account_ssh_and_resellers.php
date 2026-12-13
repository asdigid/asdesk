<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resellers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('contact_email', 254);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::table('hosting_accounts', function (Blueprint $table): void {
            $table->boolean('ssh_enabled')->default(false);
            $table->foreignId('reseller_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reseller_id');
            $table->dropColumn('ssh_enabled');
        });
        Schema::dropIfExists('resellers');
    }
};
