<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coupons (owner 2026-11-26). Our DB is the master copy; Stripe holds a
 * synced Coupon + Promotion code (ids + snapshot here, like plans).
 * Also: a Partner / Demo label on users and organizations (admin tracking).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 64)->unique(); // stored uppercase; customers type it case-insensitively
            $table->string('name');
            $table->text('note')->nullable();
            $table->decimal('percent_off', 5, 2)->nullable();
            $table->unsignedInteger('amount_off_cents')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('duration', 16); // once | repeating | forever
            $table->unsignedSmallInteger('duration_in_months')->nullable();
            $table->string('scope', 16)->default('all'); // all | personal | organization
            $table->json('product_ids')->nullable(); // null = every product
            $table->json('plan_ids')->nullable(); // null = every plan of those products
            // subscriptions | credits | both. Credit top-ups are discounted locally (no Stripe coupon);
            // a credits-only coupon is never synced to Stripe.
            $table->string('applies_to', 16)->default('subscriptions');
            $table->json('credit_packs')->nullable(); // pack sizes (credits) it applies to; null = every pack
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            // 100% coupons: collect a card at Checkout anyway (owner: default on for once/repeating,
            // off for forever; admin-editable). Off + total 0 → payment_method_collection=if_required.
            $table->boolean('require_card')->default(true);
            $table->string('stripe_coupon_id')->nullable();
            $table->string('stripe_promotion_code_id')->nullable();
            $table->json('stripe_synced')->nullable(); // snapshot of what Stripe holds
            $table->timestamp('stripe_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('coupon_id')->constrained()->cascadeOnDelete();
            $table->string('subscribable_type'); // App\Models\User | App\Models\Organization
            $table->uuid('subscribable_id');
            $table->foreignUuid('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stripe_subscription_id')->nullable();
            $table->string('source', 16); // checkout | admin | topup
            $table->string('reference')->nullable()->unique(); // checkout session id etc. (idempotency)
            $table->foreignUuid('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('discount_cents')->nullable();
            $table->timestamps();
            $table->index(['subscribable_type', 'subscribable_id']);
        });

        Schema::table('users', fn (Blueprint $t) => $t->string('label', 32)->nullable()->index());
        Schema::table('organizations', fn (Blueprint $t) => $t->string('label', 32)->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn('label'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('label'));
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupons');
    }
};
