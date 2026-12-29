<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void { Schema::create('operating_expense_audits', function(Blueprint $table){$table->uuid('id')->primary();$table->foreignUuid('organization_id')->constrained();$table->foreignUuid('expense_id')->constrained('operating_expenses')->cascadeOnDelete();$table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();$table->string('action',32);$table->json('before')->nullable();$table->json('after')->nullable();$table->timestamps();$table->index(['organization_id','expense_id','created_at'],'op_exp_audit_lookup_idx');}); }
    public function down(): void { Schema::dropIfExists('operating_expense_audits'); }
};
