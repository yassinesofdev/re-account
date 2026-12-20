<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit settings an org's owners/admins control (owner 2026-11-24: limits and alerts are between the
 * owner and their members, not platform settings). No row = defaults: no member limit, and the
 * platform's default alert thresholds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_credit_settings', function (Blueprint $table) {
            $table->foreignUuid('org_id')->primary()->constrained('organizations')->cascadeOnDelete();
            $table->decimal('member_limit', 18, 4)->nullable(); // per member per credit month; null = no limit
            $table->json('alert_thresholds')->nullable();         // null = platform default
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_credit_settings');
    }
};
