<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Single row (id = 1): one isolated DB per client.
        Schema::create('tenant_licenses', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->enum('plan_tier', ['starter_mobile_only', 'pro_hybrid', 'private_buyout'])->default('starter_mobile_only');
            $table->enum('billing_cycle', ['monthly', 'annual'])->default('monthly');
            $table->date('paid_until')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->enum('status', ['active', 'grace', 'read_only_locked'])->default('active')->index();
            $table->unsignedSmallInteger('max_brands')->nullable();
            $table->enum('maps_provider', ['osm', 'google'])->default('osm');
            $table->string('sms_quota_note')->nullable();
            $table->timestamp('updated_by_dcc_at')->nullable();
            $table->timestamps();
        });

        DB::table('tenant_licenses')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        Schema::table('backup_runs', function (Blueprint $table) {
            $table->enum('storage', ['local', 's3', 'b2'])->default('local')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', fn (Blueprint $table) => $table->dropColumn('storage'));
        Schema::dropIfExists('tenant_licenses');
    }
};
