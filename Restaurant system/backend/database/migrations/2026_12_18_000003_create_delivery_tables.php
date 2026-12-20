<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('radius_km', 6, 2);
            $table->unsignedSmallInteger('sla_minutes');
            $table->decimal('base_fee', 12, 2);
            $table->decimal('on_time_bonus', 12, 2)->default(0);
            $table->decimal('late_base_fee', 12, 2)->default(0);
            $table->unsignedSmallInteger('peak_buffer_min')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('rider_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->enum('kyc_status', ['pending', 'verified', 'rejected'])->default('pending');
            $table->boolean('is_online')->default(false)->index();
            $table->decimal('cod_deposit_balance', 12, 2)->default(0);
            $table->decimal('cod_cap', 12, 2)->default(0);
            $table->enum('tier', ['silver', 'gold', 'elite'])->default('silver');
            $table->unsignedInteger('points_balance')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_profiles');
        Schema::dropIfExists('delivery_zones');
    }
};
