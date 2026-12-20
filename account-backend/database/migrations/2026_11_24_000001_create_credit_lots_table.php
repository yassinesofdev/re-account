<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchased credits come in lots (one per top-up or manual grant) so each can expire on its own
 * date (setting purchased_credits_expiry_months). Spending from the purchased bucket uses the
 * lot that expires first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('wallet_id')->constrained('credit_wallets')->cascadeOnDelete();
            $table->string('source', 16); // topup · adjust
            $table->string('reference', 191)->nullable()->unique(); // e.g. the Stripe Checkout Session id
            $table->decimal('credits', 18, 4);
            $table->decimal('remaining', 18, 4);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['wallet_id', 'remaining']);
            $table->index(['expires_at', 'expired_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_lots');
    }
};
