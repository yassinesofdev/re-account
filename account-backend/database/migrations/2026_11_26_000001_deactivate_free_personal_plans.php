<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * No free personal plans (owner 2026-11-26): the account is separate from
 * plans, new users start with no plan and buy one from the store. Free
 * personal plans (the seeded `personal-free`) are deactivated, not deleted:
 * they stop being offered or auto-attached (defaultPlanFor only returns
 * active plans), and existing rows/subscriptions on them are kept. Org free
 * plans are untouched. Reversible from Admin → Products → Plans (Active).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('plans')
            ->where('scope', 'personal')
            ->where('price_cents', 0)
            ->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('plans')
            ->where('scope', 'personal')
            ->where('price_cents', 0)
            ->where('slug', 'personal-free')
            ->update(['is_active' => true, 'updated_at' => now()]);
    }
};
