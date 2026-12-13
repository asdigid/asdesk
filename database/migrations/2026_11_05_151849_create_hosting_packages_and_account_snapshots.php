<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('disk_space_mb')->default(0);
            $table->unsignedInteger('bandwidth_gb')->default(0);
            $table->unsignedInteger('domains_limit')->default(1);
            $table->unsignedInteger('databases_limit')->default(10);
            $table->unsignedInteger('mailboxes_limit')->default(10);
            $table->unsignedInteger('ftp_accounts_limit')->default(1);
            $table->unsignedInteger('process_limit')->default(40);
            $table->unsignedInteger('php_max_children')->default(3);
            $table->unsignedInteger('request_timeout')->default(120);
            $table->unsignedInteger('open_files')->default(1024);
            $table->boolean('backup_enabled')->default(true);
            $table->boolean('shell_access')->default(false);
            $table->timestamps();
        });
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->foreignId('hosting_package_id')->nullable()->constrained('hosting_packages')->restrictOnDelete();
            $table->json('package_snapshot')->nullable();
            $table->unsignedInteger('php_max_children')->nullable();
            $table->unsignedInteger('request_timeout')->nullable();
            $table->unsignedInteger('open_files')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hosting_package_id');
            $table->dropColumn(['package_snapshot', 'php_max_children', 'request_timeout', 'open_files']);
        });
        Schema::dropIfExists('hosting_packages');
    }
};
