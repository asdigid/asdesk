<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->string('document_root', 512)->nullable();
            $table->boolean('ssl_requested')->default(false);
        });

        DB::table('hosting_accounts')->select(['id', 'username'])->orderBy('id')->chunkById(100, function (Collection $accounts): void {
            foreach ($accounts as $account) {
                DB::table('hosting_accounts')->where('id', $account->id)->update([
                    'document_root' => '/home/'.$account->username.'/public_html',
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->dropColumn(['document_root', 'ssl_requested']);
        });
    }
};
