<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_details', function (Blueprint $table) {
            $table->string('price_tier', 16)->default('retail')->after('sort_order');
            $table->foreignUuid('promotion_id')->nullable()->after('price_tier')->constrained('promotions')->nullOnDelete();
            $table->json('pricing_snapshot')->nullable()->after('promotion_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_details', function (Blueprint $table) {
            $table->dropForeign(['promotion_id']);
            $table->dropColumn(['price_tier', 'promotion_id', 'pricing_snapshot']);
        });
    }
};
