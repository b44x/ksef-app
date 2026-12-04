<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Off unless the owner turns it on: the app never writes to a buyer on its own initiative before that.
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('auto_reminders')->default(false);
            $table->unsignedSmallInteger('reminder_after_days')->default(3);
        });
        // "invoice" (the invoice itself) or "reminder": reminders are counted so that nobody is written to forever.
        Schema::table('invoice_emails', fn (Blueprint $table) => $table->string('kind', 12)->default('invoice'));
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['auto_reminders', 'reminder_after_days']));
        Schema::table('invoice_emails', fn (Blueprint $t) => $t->dropColumn('kind'));
    }
};
