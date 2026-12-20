<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('status', ['pending', 'auto_matched', 'approved', 'rejected', 'refunded'])->default('pending')->change();
            $table->string('payer_phone', 20)->nullable()->after('mfs_personal_sim_id')->index();
            $table->decimal('received_amount', 12, 2)->nullable()->after('amount');
        });

        Schema::table('mfs_personal_sims', function (Blueprint $table) {
            // YYYY-MM that month_used belongs to; a new month counts as zero without a reset job.
            $table->char('usage_month', 7)->nullable()->after('month_used');
        });

        Schema::table('orders', function (Blueprint $table) {
            // Client PC / kitchen printer polls for this.
            $table->timestamp('kot_requested_at')->nullable()->after('delivered_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['kot_requested_at']);
            $table->dropColumn('kot_requested_at');
        });

        Schema::table('mfs_personal_sims', function (Blueprint $table) {
            $table->dropColumn('usage_month');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['payer_phone']);
            $table->dropColumn(['payer_phone', 'received_amount']);
            $table->enum('status', ['pending', 'approved', 'rejected', 'refunded'])->default('pending')->change();
        });
    }
};
