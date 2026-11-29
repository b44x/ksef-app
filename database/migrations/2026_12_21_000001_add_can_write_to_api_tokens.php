<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A token reads by default; one made with this switch may also create draft invoices (never issue or send them).
        Schema::table('api_tokens', fn (Blueprint $t) => $t->boolean('can_write')->default(false));
    }

    public function down(): void
    {
        Schema::table('api_tokens', fn (Blueprint $t) => $t->dropColumn('can_write'));
    }
};
