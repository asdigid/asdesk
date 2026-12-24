<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbound_mail_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('transport', 8);
            $table->string('from_address', 254);
            $table->string('from_name', 120);
            $table->string('host', 253)->nullable();
            $table->unsignedSmallInteger('port')->nullable();
            $table->string('scheme', 5)->nullable();
            $table->string('username', 254)->nullable();
            $table->text('password')->nullable();
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_mail_settings');
    }
};
