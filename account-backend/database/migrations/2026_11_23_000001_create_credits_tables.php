<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credits phase 1 (.project/plans/credits.md): super-admin settings, wallets, an
 * append-only ledger, product usage reports, and the included credits per plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Super-admin settings (key → JSON value). Missing keys fall back to config/credits.php.
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->json('value')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // One wallet per owner: kind org (the org pool), seat (a member's monthly
        // allowance in an org) or personal (a solo user). owner_key keeps them unique.
        Schema::create('credit_wallets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 16);
            $table->string('owner_key', 120)->unique();
            $table->foreignUuid('org_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            // Included = monthly grants (reset per the setting); purchased = top-ups (later).
            $table->decimal('included_balance', 18, 4)->default(0);
            $table->decimal('purchased_balance', 18, 4)->default(0);
            $table->string('period', 7)->nullable(); // last granted month, YYYY-MM
            $table->timestamps();
            $table->index(['org_id', 'kind']);
        });

        // What a product reported (one row per idempotency key per product).
        Schema::create('credit_usage_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('idempotency_key', 191);
            $table->uuid('user_id');
            $table->uuid('org_id')->nullable();
            $table->string('meter', 100);
            $table->json('usage');
            $table->decimal('credits', 18, 4);
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['product_id', 'idempotency_key']);
        });

        // Append-only: rows are never updated or deleted (the model refuses).
        Schema::create('credit_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('wallet_id')->constrained('credit_wallets')->cascadeOnDelete();
            $table->string('type', 16);   // grant · expire · usage (later: topup, adjust)
            $table->string('bucket', 16); // included · purchased
            $table->decimal('amount', 18, 4); // signed
            $table->decimal('balance_after', 18, 4); // wallet total after this row
            $table->string('period', 7)->nullable();
            $table->uuid('product_id')->nullable();
            $table->uuid('user_id')->nullable();
            $table->foreignId('usage_report_id')->nullable()->constrained('credit_usage_reports')->nullOnDelete();
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['wallet_id', 'id']);
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('included_credits')->default(0); // per subscriber per month
            $table->unsignedInteger('credits_per_seat')->default(0);  // per seat per month
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['included_credits', 'credits_per_seat']);
        });
        Schema::dropIfExists('credit_ledger');
        Schema::dropIfExists('credit_usage_reports');
        Schema::dropIfExists('credit_wallets');
        Schema::dropIfExists('settings');
    }
};
