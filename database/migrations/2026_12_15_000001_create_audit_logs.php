<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who did what, when: append-only. Texts are stored as they were said (in English keys + context), never edited.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name')->nullable();       // who (empty for the scheduler and queue)
            $table->string('event', 64);                    // e.g. invoice.issued
            $table->string('subject', 255)->nullable();     // what it was about, e.g. the invoice number
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
