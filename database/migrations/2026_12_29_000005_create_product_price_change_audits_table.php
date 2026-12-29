<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('product_price_change_audits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('product_id')->index();
            $table->string('scope', 24);
            $table->uuid('store_id')->nullable()->index();
            $table->uuid('inventory_id')->nullable()->index();
            $table->string('field', 16);
            $table->decimal('old_value', 12, 2)->nullable();
            $table->decimal('new_value', 12, 2)->nullable();
            $table->string('operation', 24);
            $table->boolean('overwrite_local')->default(false);
            $table->uuid('user_id')->nullable()->index();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['organization_id', 'product_id', 'created_at'], 'product_price_history_idx');
        });
    }
    public function down(): void { Schema::dropIfExists('product_price_change_audits'); }
};
