<?php

use App\Receiving\ReadInvoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('received_invoices', function (Blueprint $table) {
            // When the seller wants the money (from the invoice), and the day the company paid it (a note kept here, not a bank link).
            $table->date('due_date')->nullable();
            $table->date('paid_on')->nullable();
        });

        // Invoices received before this migration get their due date from the document they came in.
        $reader = new ReadInvoice;
        foreach (DB::table('received_invoices')->get(['id', 'xml']) as $row) {
            try {
                $due = $reader->summary($row->xml)['due_date'];
            } catch (Throwable) {
                continue;
            }
            if ($due !== null) {
                DB::table('received_invoices')->where('id', $row->id)->update(['due_date' => $due]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('received_invoices', fn (Blueprint $t) => $t->dropColumn(['due_date', 'paid_on']));
    }
};
