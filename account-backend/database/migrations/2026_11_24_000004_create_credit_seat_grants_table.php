<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seats already given credits in an org's credit month, per product (seats_bought mode). A
 * mid-month seat increase grants only seats above this number, so the same increase is never
 * granted twice and removed-then-re-added seats don't earn twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_seat_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('period', 10);
            $table->unsignedInteger('seats');
            $table->timestamps();
            $table->unique(['org_id', 'product_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_seat_grants');
    }
};
