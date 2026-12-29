<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_audits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('store_id')->index();
            $table->uuid('inventory_id')->index();
            $table->uuid('active_inventory_id')->nullable();
            $table->uuid('seller_id')->index();
            $table->uuid('created_by');
            $table->uuid('reviewed_by')->nullable();
            $table->string('status', 24)->default('active')->index();
            $table->string('name', 150);
            $table->text('review_reason')->nullable();
            $table->timestamp('started_at', 6)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id','active_inventory_id'], 'stock_audit_active_inventory_unique');
        });
        Schema::create('inventory_audit_scope', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('audit_id')->index();
            $table->uuid('inventory_detail_id');
            $table->uuid('product_id');
            $table->string('product_name');
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();
            $table->unique(['audit_id','inventory_detail_id'],'stock_audit_scope_unique');
            $table->index(['audit_id','barcode'],'stock_audit_barcode_idx');
            $table->index(['audit_id','sku'],'stock_audit_sku_idx');
        });
        Schema::create('inventory_audit_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('audit_id')->index();
            $table->uuid('scope_id');
            $table->uuid('seller_id');
            $table->integer('expected_quantity');
            $table->integer('actual_quantity');
            $table->decimal('expected_price',12,2);
            $table->decimal('actual_price',12,2);
            $table->string('price_source',24);
            $table->timestamp('counted_at', 6);
            $table->json('movements_at_count')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->json('history')->nullable();
            $table->boolean('quantity_applied')->default(false);
            $table->boolean('price_applied')->default(false);
            $table->integer('applied_quantity_value')->nullable();
            $table->decimal('applied_price_value',12,2)->nullable();
            $table->decimal('applied_movement_delta',18,6)->nullable();
            $table->decimal('applied_sold_after_count',18,6)->nullable();
            $table->timestamp('quantity_applied_at')->nullable();
            $table->timestamp('price_applied_at')->nullable();
            $table->text('quantity_review_reason')->nullable();
            $table->text('price_review_reason')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->unique(['audit_id','scope_id'],'stock_audit_record_unique');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('inventory_audit_records');
        Schema::dropIfExists('inventory_audit_scope');
        Schema::dropIfExists('inventory_audits');
    }
};
