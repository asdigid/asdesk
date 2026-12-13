<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('resellers', 'hosting_feature_set_id')) {
            Schema::table('resellers', function (Blueprint $table): void {
                $table->foreignId('hosting_feature_set_id')->nullable();
            });
        }

        foreach (Schema::getForeignKeys('resellers') as $key) {
            if ($key['columns'] === ['hosting_feature_set_id'] && $key['foreign_table'] === 'hosting_feature_sets') {
                return;
            }
        }

        Schema::table('resellers', function (Blueprint $table): void {
            $table->foreign('hosting_feature_set_id')->references('id')->on('hosting_feature_sets')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('resellers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('hosting_feature_set_id');
        });
    }
};
