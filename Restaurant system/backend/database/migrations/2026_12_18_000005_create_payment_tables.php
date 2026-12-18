<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mfs_personal_sims', function (Blueprint $table) {
            $table->id();
            $table->enum('provider', ['bkash', 'nagad']);
            $table->string('number', 20);
            $table->decimal('monthly_cap', 12, 2);
            $table->decimal('month_used', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['provider', 'number']);
            $table->index(['provider', 'is_active']);
        });

        Schema::table('pantry_restocks', function (Blueprint $table) {
            $table->foreign('mfs_personal_sim_id')->references('id')->on('mfs_personal_sims')->restrictOnDelete();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('meal_subscription_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('method', ['cod', 'bkash', 'nagad']);
            $table->enum('mode', ['trxid', 'official_api'])->nullable();
            $table->foreignId('mfs_personal_sim_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('trx_id', 64)->nullable();
            $table->char('sender_last4', 4)->nullable();
            $table->decimal('amount', 12, 2);
            $table->enum('status', ['pending', 'approved', 'rejected', 'refunded'])->default('pending');
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            // method is the provider; NULL trx_id (COD) never collides.
            $table->unique(['method', 'trx_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::table('pantry_restocks', function (Blueprint $table) {
            $table->dropForeign(['mfs_personal_sim_id']);
        });
        Schema::dropIfExists('mfs_personal_sims');
    }
};
