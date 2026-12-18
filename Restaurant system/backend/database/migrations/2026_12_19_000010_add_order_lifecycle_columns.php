<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STATUSES = ['pending_payment', 'pending_approval', 'accepted', 'preparing', 'ready_for_pickup', 'out_for_delivery', 'delivered', 'cancelled', 'voided'];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->enum('status', self::STATUSES)->default('pending_payment')->change();
            $table->dropColumn(['pickup_pin_hash', 'delivery_otp_hash']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->enum('payment_method', ['cod', 'bkash', 'nagad'])->nullable()->after('mode');
            $table->string('label', 64)->nullable()->after('payment_method');
            // Encrypted at rest; shown only to the assigned rider (PIN) and the owning customer (OTP).
            $table->text('pickup_pin')->nullable()->after('total');
            $table->text('delivery_otp')->nullable()->after('pickup_pin');
            $table->decimal('drop_lat', 10, 7)->nullable()->after('delivery_zone_id');
            $table->decimal('drop_lng', 10, 7)->nullable()->after('drop_lat');
            $table->foreignId('subscription_calendar_id')->nullable()->after('meal_subscription_id')->constrained('subscription_calendar')->nullOnDelete();
            $table->enum('sla_result', ['on_time', 'late'])->nullable()->after('sla_minutes');
            $table->timestamp('accepted_at')->nullable()->after('sla_result');
            $table->timestamp('ready_at')->nullable()->after('accepted_at');
        });

        Schema::table('order_gps_latest', function (Blueprint $table) {
            $table->decimal('speed', 6, 2)->nullable()->after('heading');
        });

        Schema::table('order_gps_pings', function (Blueprint $table) {
            $table->decimal('speed', 6, 2)->nullable()->after('heading');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['customer', 'rider', 'cashier', 'kitchen', 'manager', 'owner'])->default('customer')->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['customer', 'rider', 'cashier', 'manager', 'owner'])->default('customer')->change();
        });

        Schema::table('order_gps_pings', fn (Blueprint $table) => $table->dropColumn('speed'));
        Schema::table('order_gps_latest', fn (Blueprint $table) => $table->dropColumn('speed'));

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subscription_calendar_id');
            $table->dropColumn(['payment_method', 'label', 'pickup_pin', 'delivery_otp', 'drop_lat', 'drop_lng', 'sla_result', 'accepted_at', 'ready_at']);
            $table->string('pickup_pin_hash')->nullable();
            $table->string('delivery_otp_hash')->nullable();
            $table->enum('status', ['pending', 'confirmed', 'preparing', 'ready', 'picked_up', 'delivered', 'cancelled'])->default('pending')->change();
        });
    }
};
