<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Credit holds were removed the same day they were added (owner 2026-12-03: post-paid, no hold
 * before the answer, .project/plans/credits.md). Drops the table where an earlier local build
 * created it (it only held test rows) and the two hold settings; a no-op elsewhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('credit_holds');
        DB::table('settings')->whereIn('key', ['credit_hold_credits', 'credit_hold_minutes'])->delete();
    }

    public function down(): void
    {
        // Nothing to restore: holds are not part of the design.
    }
};
