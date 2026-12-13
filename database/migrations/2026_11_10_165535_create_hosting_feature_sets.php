<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hosting_feature_sets')) {
            Schema::create('hosting_feature_sets', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 80)->unique();
                $table->json('capabilities');
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('hosting_packages', 'hosting_feature_set_id')) {
            Schema::table('hosting_packages', function (Blueprint $table): void {
                $table->foreignId('hosting_feature_set_id')->nullable();
            });
        }

        foreach (Schema::getForeignKeys('hosting_packages') as $key) {
            if ($key['columns'] === ['hosting_feature_set_id'] && $key['foreign_table'] === 'hosting_feature_sets') {
                return;
            }
        }

        Schema::table('hosting_packages', function (Blueprint $table): void {
            $table->foreign('hosting_feature_set_id')->references('id')->on('hosting_feature_sets')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('hosting_packages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('hosting_feature_set_id');
        });

        Schema::dropIfExists('hosting_feature_sets');
    }
};
