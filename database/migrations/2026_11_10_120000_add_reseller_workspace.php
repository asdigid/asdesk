<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('reseller_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->json('settings');
        });
        Schema::table('resellers', function (Blueprint $table): void {
            $table->foreignId('login_user_id')->nullable()->unique()->constrained('users')->restrictOnDelete();
            $table->json('privileges')->nullable();
            $table->json('approved_packages')->nullable();
            $table->json('nameservers')->nullable();
            $table->string('shared_ip', 15)->nullable();
        });
        Schema::create('reseller_activity', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reseller_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 180);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_activity');
        Schema::table('resellers', function (Blueprint $table): void {
            $table->dropForeign(['login_user_id']);
            $table->dropUnique(['login_user_id']);
            $table->dropColumn(['login_user_id', 'privileges', 'approved_packages', 'nameservers', 'shared_ip']);
        });
        Schema::dropIfExists('reseller_presets');
    }
};
