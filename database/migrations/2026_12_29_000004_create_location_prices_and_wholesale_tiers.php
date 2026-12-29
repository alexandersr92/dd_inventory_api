<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('product_location_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('product_id')->index();
            $table->string('scope', 24);
            $table->string('location_key', 90);
            $table->uuid('store_id')->nullable()->index();
            $table->uuid('inventory_id')->nullable()->index();
            $table->decimal('price', 12, 2)->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['organization_id','product_id','location_key'], 'product_location_prices_unique');
        });
        Schema::create('wholesale_tiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->string('name', 120);
            $table->string('code', 40);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id','code']);
        });
        Schema::create('wholesale_price_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('wholesale_tier_id')->index();
            $table->uuid('product_id')->index();
            $table->string('type', 24);
            $table->decimal('value', 12, 2);
            $table->string('scope', 24)->default('global');
            $table->string('location_key', 90);
            $table->uuid('store_id')->nullable()->index();
            $table->uuid('inventory_id')->nullable()->index();
            $table->timestamps();
            $table->unique(['organization_id','wholesale_tier_id','product_id','location_key'], 'wholesale_rule_unique');
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->uuid('wholesale_tier_id')->nullable()->index();
        });
        Schema::table('invoice_details', function (Blueprint $table) {
            $table->uuid('wholesale_tier_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_details', fn (Blueprint $table) => $table->dropColumn('wholesale_tier_id'));
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('wholesale_tier_id'));
        Schema::dropIfExists('wholesale_price_rules');
        Schema::dropIfExists('wholesale_tiers');
        Schema::dropIfExists('product_location_prices');
    }
};
