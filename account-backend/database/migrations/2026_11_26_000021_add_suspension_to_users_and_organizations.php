<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suspension (.project/plans/admin-accounts.md): a super admin suspends a user (no sign-in, no
 * products) or an org (no product use in that org's context; billing untouched).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'organizations'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('suspended_at')->nullable();
                $t->uuid('suspended_by')->nullable();
                $t->string('suspended_reason', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['users', 'organizations'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn(['suspended_at', 'suspended_by', 'suspended_reason']);
            });
        }
    }
};
