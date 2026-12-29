<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 32);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('priority')->default(100);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->decimal('value', 12, 2)->nullable();
            $table->decimal('buy_quantity', 12, 3)->nullable();
            $table->foreignUuid('buy_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->decimal('reward_quantity', 12, 3)->nullable();
            $table->foreignUuid('reward_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'is_active', 'starts_at', 'ends_at'], 'promotions_active_dates_idx');
            $table->index(['organization_id', 'buy_product_id'], 'promotions_buy_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
    }
};
