<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (!Schema::hasColumn('stores', 'proforma_number')) {
                $table->integer('proforma_number')->default(0)->after('invoice_number');
            }
        });

        Schema::table('invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('invoices', 'converted_invoice_id')) {
                $table->uuid('converted_invoice_id')->nullable()->after('converted_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            if (Schema::hasColumn('invoices', 'converted_invoice_id')) {
                $table->dropColumn('converted_invoice_id');
            }
        });

        Schema::table('stores', function (Blueprint $table) {
            if (Schema::hasColumn('stores', 'proforma_number')) {
                $table->dropColumn('proforma_number');
            }
        });
    }
};
