<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('customer_chat_grants', function (Blueprint $table): void {
            $table->id();
            $table->char('token_hash', 64);
            $table->string('order_code');
            $table->foreignId('thread_id')->constrained('chat_threads')->cascadeOnDelete();
            $table->string('phone', 30);
            $table->char('pin_fingerprint', 64)->nullable();
            $table->timestamp('verified_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['token_hash', 'order_code'], 'customer_chat_grants_token_hash_order_code_unique');
            $table->index('order_code', 'customer_chat_grants_order_code_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_chat_grants');
    }
};
