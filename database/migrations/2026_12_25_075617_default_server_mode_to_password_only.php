<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('asdig_mfa_policy')->where('id', 1)->update(['server_mode' => false]);
    }

    /** Keep the administrator's chosen security policy when rolling back application code. */
    public function down(): void {}
};
