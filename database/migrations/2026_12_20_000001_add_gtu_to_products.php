<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The GTU code a product is usually sold under, copied to the invoice line when the product is picked.
        Schema::table('products', fn (Blueprint $t) => $t->string('gtu', 6)->nullable());
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('gtu'));
    }
};
