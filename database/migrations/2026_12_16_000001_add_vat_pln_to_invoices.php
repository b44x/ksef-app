<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // The VAT of a foreign-currency invoice converted to zloty with its exchange rate, as the SDK computed it.
            $table->decimal('vat_total_pln', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('vat_total_pln'));
    }
};
