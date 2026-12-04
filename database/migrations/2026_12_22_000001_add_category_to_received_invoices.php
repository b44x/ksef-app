<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a cost is for ("Fuel", "Rent", ...): free text of the owner's own, summed up in the reports.
        Schema::table('received_invoices', function (Blueprint $table) {
            $table->string('category', 60)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('received_invoices', function (Blueprint $t) {
            $t->dropIndex(['category']);
            $t->dropColumn('category');
        });
    }
};
