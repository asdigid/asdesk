<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asdig_mfa_policy', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->boolean('admin_login')->default(false);
            $table->boolean('admin_files')->default(false);
            $table->boolean('client_files')->default(false);
        });

        DB::table('asdig_mfa_policy')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('asdig_mfa_policy');
    }
};
