<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('virtual_brand_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('plan_days');
            $table->string('plan_type', 32);
            $table->enum('status', ['pending', 'active', 'paused', 'cancelled', 'completed'])->default('pending');
            $table->decimal('price', 12, 2);
            $table->date('start_date');
            $table->date('end_date')->index();
            $table->timestamps();
            $table->index(['customer_id', 'status']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('virtual_brand_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('meal_subscription_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('rider_profile_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('delivery_zone_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('mode', ['on_demand', 'subscription', 'rider_reward', 'dine_in']);
            $table->enum('status', ['pending', 'confirmed', 'preparing', 'ready', 'picked_up', 'delivered', 'cancelled'])->default('pending');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('delivery_fee', 12, 2)->default(0);
            $table->decimal('vat_amount', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('pickup_pin_hash')->nullable();
            $table->string('delivery_otp_hash')->nullable();
            $table->unsignedSmallInteger('sla_minutes')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['virtual_brand_id', 'created_at']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('qty');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->json('options_json')->nullable();
            $table->timestamps();
        });

        Schema::create('subscription_calendar', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meal_subscription_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->enum('status', ['scheduled', 'skipped', 'paused', 'swapped', 'delivered'])->default('scheduled');
            $table->json('menu_selection_json')->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['meal_subscription_id', 'date']);
            $table->index(['date', 'status']);
        });

        Schema::create('quota_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_quota_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('qty');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['daily_quota_id', 'order_id']);
        });

        Schema::create('rider_point_txns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rider_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->integer('points');
            $table->unsignedInteger('balance_after');
            $table->string('reason', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['rider_profile_id', 'created_at']);
        });

        Schema::create('order_gps_latest', function (Blueprint $table) {
            $table->foreignId('order_id')->primary()->constrained()->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedSmallInteger('heading')->nullable();
            $table->timestamp('updated_at')->useCurrent();
        });

        Schema::create('order_gps_pings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedSmallInteger('heading')->nullable();
            $table->timestamp('recorded_at')->index();
            $table->index(['order_id', 'recorded_at']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE meal_subscriptions ADD CONSTRAINT meal_subscriptions_plan_days CHECK (plan_days IN (15, 20, 30))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_gps_pings');
        Schema::dropIfExists('order_gps_latest');
        Schema::dropIfExists('rider_point_txns');
        Schema::dropIfExists('quota_locks');
        Schema::dropIfExists('subscription_calendar');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('meal_subscriptions');
    }
};
