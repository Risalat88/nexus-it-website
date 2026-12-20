<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pantry_restocks', function (Blueprint $table) {
            $table->id();
            $table->string('supplier_name')->nullable();
            $table->string('invoice_no', 64)->nullable();
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->enum('paid_via', ['cash', 'mfs_sim', 'supplier_payable'])->default('supplier_payable');
            // FK added in the payments migration, once mfs_personal_sims exists.
            $table->unsignedBigInteger('mfs_personal_sim_id')->nullable()->index();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at')->index();
            $table->timestamps();
        });

        Schema::create('pantry_restock_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pantry_restock_id')->constrained()->cascadeOnDelete();
            $table->foreignId('raw_ingredient_id')->constrained()->restrictOnDelete();
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_cost', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->timestamps();
        });

        Schema::create('daily_quotas', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('total_qty')->default(0);
            $table->unsignedInteger('subscription_reserved_qty')->default(0);
            $table->unsignedInteger('on_demand_qty')->default(0);
            $table->unsignedInteger('soft_locked_qty')->default(0);
            $table->timestamps();
            $table->unique(['date', 'menu_item_id']);
        });

        Schema::create('stock_wastage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('raw_ingredient_id')->constrained()->restrictOnDelete();
            $table->decimal('qty', 12, 3);
            $table->decimal('cost', 12, 2);
            $table->string('reason');
            $table->foreignId('logged_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('logged_at')->index();
            $table->timestamps();
        });

        Schema::create('stock_alarms', function (Blueprint $table) {
            $table->id();
            // Exactly one of: an ingredient alarm, or a daily batch quota alarm.
            $table->foreignId('raw_ingredient_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('daily_quota_id')->nullable()->constrained()->cascadeOnDelete();
            $table->enum('tier', ['amber', 'red']);
            $table->enum('status', ['open', 'acknowledged', 'resolved'])->default('open');
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('triggered_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'tier']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_alarms');
        Schema::dropIfExists('stock_wastage_logs');
        Schema::dropIfExists('daily_quotas');
        Schema::dropIfExists('pantry_restock_lines');
        Schema::dropIfExists('pantry_restocks');
    }
};
