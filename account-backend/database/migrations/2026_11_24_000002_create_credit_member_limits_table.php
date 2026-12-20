<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-member monthly limit on spending from the org pool (set by org owners/admins).
 * No row = the default setting (default_member_pool_limit). monthly_limit null = unlimited,
 * 0 = no pool access (the member only uses their own seat credits).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_member_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('monthly_limit', 18, 4)->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['org_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_member_limits');
    }
};
