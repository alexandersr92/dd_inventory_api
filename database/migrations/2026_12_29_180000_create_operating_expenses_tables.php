<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('operating_expenses', function(Blueprint $table){
            $table->uuid('id')->primary(); $table->foreignUuid('organization_id')->constrained();
            $table->foreignUuid('category_id')->nullable()->constrained('expense_categories')->nullOnDelete();
            $table->foreignUuid('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('inventory_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('supplier')->nullable(); $table->string('beneficiary')->nullable(); $table->string('description'); $table->string('reference')->nullable(); $table->string('currency',3)->default('NIO');
            $table->date('document_date'); $table->date('due_date')->nullable(); $table->decimal('subtotal',14,2); $table->decimal('tax',14,2)->default(0); $table->decimal('total',14,2); $table->decimal('paid_amount',14,2)->default(0);
            $table->string('status')->default('pending'); $table->text('notes')->nullable(); $table->timestamp('cancelled_at')->nullable(); $table->timestamps();
            $table->index(['organization_id','document_date']); $table->index(['organization_id','status']);
        });
        Schema::create('operating_expense_payments',function(Blueprint $table){
            $table->uuid('id')->primary(); $table->foreignUuid('organization_id')->constrained(); $table->foreignUuid('expense_id')->constrained('operating_expenses')->cascadeOnDelete(); $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount',14,2); $table->date('payment_date'); $table->string('method'); $table->string('reference')->nullable(); $table->foreignUuid('cash_transaction_id')->nullable()->constrained('cash_transactions')->nullOnDelete(); $table->timestamps(); $table->index(['organization_id','payment_date']);
        });
    }
    public function down(): void { Schema::dropIfExists('operating_expense_payments'); Schema::dropIfExists('operating_expenses'); }
};
