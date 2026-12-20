<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $triggers = [
        'journal_entries_no_update', 'journal_entries_no_delete', 'journal_entries_period_lock',
        'journal_lines_no_update', 'journal_lines_no_delete',
    ];

    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->enum('type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $table->foreignId('mfs_personal_sim_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('accounting_period_locks', function (Blueprint $table) {
            $table->id();
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('locked_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('locked_at')->useCurrent();
            $table->index(['period_start', 'period_end']);
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->timestamp('posted_at')->index();
            $table->string('event', 32);
            $table->string('memo')->nullable();
            $table->nullableMorphs('source');
            $table->foreignId('cost_center_brand_id')->nullable()->constrained('virtual_brands')->restrictOnDelete();
            // NULL for system postings (cron).
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            // SEC-02: a void is a new reversing entry; requester and approver are recorded on it at insert.
            $table->foreignId('reverses_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->string('void_reason')->nullable();
            $table->foreignId('void_requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('void_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('void_pin_verified_at')->nullable();
            $table->timestamp('void_approved_at')->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64)->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['source_type', 'source_id', 'event']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->string('account_code', 64);
            $table->foreign('account_code')->references('code')->on('accounts')->restrictOnUpdate()->restrictOnDelete();
            $table->foreignId('cost_center_brand_id')->nullable()->constrained('virtual_brands')->restrictOnDelete();
            $table->decimal('debit', 12, 2)->default(0);
            $table->decimal('credit', 12, 2)->default(0);
            $table->string('memo')->nullable();
            $table->index(['account_code', 'journal_entry_id']);
        });

        $now = now();
        DB::table('accounts')->insert(array_map(fn (array $a) => [
            'code' => $a[0], 'name' => $a[1], 'type' => $a[2], 'created_at' => $now, 'updated_at' => $now,
        ], [
            ['cash', 'Cash', 'asset'],
            ['raw_material_inventory', 'Raw Material Inventory', 'asset'],
            ['bkash_merchant', 'bKash Merchant', 'asset'],
            ['nagad_merchant', 'Nagad Merchant', 'asset'],
            ['cod_clearing', 'COD Clearing', 'asset'],
            ['supplier_payable', 'Supplier Payable', 'liability'],
            ['vat_payable', 'VAT Payable', 'liability'],
            ['unearned_subscription_liability', 'Unearned Subscription Liability', 'liability'],
            ['rider_earnings_payable', 'Rider Earnings Payable', 'liability'],
            ['food_sales_revenue', 'Food Sales Revenue', 'income'],
            ['recognized_subscription_revenue', 'Recognized Subscription Revenue', 'income'],
            ['cogs', 'Cost of Goods Sold', 'expense'],
            ['delivery_commission_expense', 'Delivery Commission Expense', 'expense'],
            ['rider_incentive_expense', 'Rider Incentive Expense', 'expense'],
            ['kitchen_wastage_expense', 'Kitchen Wastage Expense', 'expense'],
        ]));

        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_one_side CHECK ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))');
        DB::statement('ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_void_dual_approval CHECK (reverses_entry_id IS NULL OR (void_requested_by IS NOT NULL AND void_approved_by IS NOT NULL AND void_requested_by <> void_approved_by AND void_approved_at IS NOT NULL))');

        // Shared hosts may deny CREATE TRIGGER; the app's Eloquent immutability guards + hash chain then carry the rule.
        try {
            foreach (['journal_entries', 'journal_lines'] as $t) {
                DB::unprepared("CREATE TRIGGER {$t}_no_update BEFORE UPDATE ON {$t} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$t} is append-only'");
                DB::unprepared("CREATE TRIGGER {$t}_no_delete BEFORE DELETE ON {$t} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$t} is append-only'");
            }
            DB::unprepared("CREATE TRIGGER journal_entries_period_lock BEFORE INSERT ON journal_entries FOR EACH ROW
                BEGIN
                    IF EXISTS (SELECT 1 FROM accounting_period_locks WHERE DATE(NEW.posted_at) BETWEEN period_start AND period_end) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting period is locked';
                    END IF;
                END");
        } catch (QueryException $e) {
            $this->dropTriggers();
            Log::warning('Ledger triggers not created; relying on Eloquent guards.', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->dropTriggers();
        }
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounting_period_locks');
        Schema::dropIfExists('accounts');
    }

    private function dropTriggers(): void
    {
        foreach ($this->triggers as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }
};
