<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosting_domains', function (Blueprint $table) {
            $table->string('parent_domain', 253)->nullable()->index();
        });
        $accounts = DB::table('hosting_accounts')->pluck('primary_domain', 'id');
        DB::table('hosting_domains')->whereIn('kind', ['subdomain', 'observed'])->orderBy('id')->chunkById(200, function ($rows) use ($accounts): void {
            foreach ($rows as $row) {
                $parent = $accounts[$row->hosting_account_id] ?? null;
                if ($parent && str_ends_with($row->name, '.'.$parent)) {
                    DB::table('hosting_domains')->where('id', $row->id)->update(['parent_domain' => $parent]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('hosting_domains', function (Blueprint $table) {
            $table->dropColumn('parent_domain');
        });
    }
};
