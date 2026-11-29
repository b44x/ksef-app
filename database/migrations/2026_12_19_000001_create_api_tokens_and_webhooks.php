<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Read-only access to one company's data for other programs. Only a hash of the token is kept; the token itself is shown once.
        Schema::create('api_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('token_hash', 64)->unique();
            $table->string('prefix', 12);           // the first characters, so a person can tell tokens apart
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        // Where to tell other programs that something happened (an invoice was accepted, ...).
        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->text('secret');                  // encrypted; signs every delivery
            $table->json('events');
            $table->boolean('active')->default(true);
            $table->timestamp('last_delivery_at')->nullable();
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhooks');
        Schema::dropIfExists('api_tokens');
    }
};
