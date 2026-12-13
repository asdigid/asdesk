<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->string('ssl_status', 24)->default('not_requested');
            $table->text('provisioning_error')->nullable();
            $table->timestamp('provisioned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->dropColumn(['ssl_status', 'provisioning_error', 'provisioned_at']);
        });
    }
};
