<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // An advance invoice (kind "advance"): the gross payment received, its VAT rate and the day it came in.
            $table->decimal('advance_amount', 14, 2)->nullable();
            $table->string('advance_rate', 8)->nullable();
            $table->date('advance_paid_on')->nullable();
        });

        // A settlement (final) invoice (kind "settlement") and the advance invoices it settles.
        Schema::create('invoice_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('advance_id')->constrained('invoices')->cascadeOnDelete();
            $table->unique(['invoice_id', 'advance_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_advances');
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['advance_amount', 'advance_rate', 'advance_paid_on']));
    }
};
