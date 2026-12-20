<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('virtual_brands', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('logo_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('virtual_brand_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('sku', 64)->nullable()->unique();
            $table->decimal('price', 12, 2);
            $table->boolean('is_combo')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_sold_out')->default(false);
            $table->timestamps();
            $table->index(['virtual_brand_id', 'is_active']);
        });

        Schema::create('combo_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedTinyInteger('min_select')->default(1);
            $table->unsignedTinyInteger('max_select')->default(1);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('combo_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('combo_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->decimal('extra_price', 12, 2)->default(0);
            $table->boolean('is_sold_out')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['combo_group_id', 'menu_item_id']);
        });

        Schema::create('raw_ingredients', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('unit', 16);
            $table->decimal('current_qty', 12, 3)->default(0);
            $table->decimal('low_stock_threshold', 12, 3)->default(0);
            $table->decimal('avg_cost', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('recipe_bom_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('combo_option_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('raw_ingredient_id')->constrained()->restrictOnDelete();
            $table->decimal('qty', 12, 3);
            $table->decimal('wastage_pct', 5, 2)->default(0);
            $table->timestamps();
            $table->unique(['menu_item_id', 'combo_option_id', 'raw_ingredient_id'], 'recipe_bom_lines_owner_ingredient_unique');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE recipe_bom_lines ADD CONSTRAINT recipe_bom_lines_one_owner CHECK ((menu_item_id IS NULL) <> (combo_option_id IS NULL))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_bom_lines');
        Schema::dropIfExists('raw_ingredients');
        Schema::dropIfExists('combo_options');
        Schema::dropIfExists('combo_groups');
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('virtual_brands');
    }
};
