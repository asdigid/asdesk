<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (Schema::getForeignKeys('hosting_packages') as $key) {
            if ($key['columns'] === ['hosting_feature_set_id'] && $key['foreign_table'] === 'hosting_feature_sets') {
                Schema::table('hosting_packages', function (Blueprint $table) use ($key): void {
                    $table->dropForeign($key['name'] ?? ['hosting_feature_set_id']);
                });
                break;
            }
        }

        if (Schema::hasColumn('hosting_packages', 'hosting_feature_set_id')) {
            Schema::table('hosting_packages', function (Blueprint $table): void {
                $table->dropColumn('hosting_feature_set_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('hosting_packages', function (Blueprint $table): void {
            $table->foreignId('hosting_feature_set_id')->nullable()->constrained()->restrictOnDelete();
        });
    }
};
