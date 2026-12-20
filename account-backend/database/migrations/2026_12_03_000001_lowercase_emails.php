<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Emails are case-insensitive (auth audit 2026-12-03): store them lowercase and enforce
 * uniqueness on lower(email). Stops (no changes) if two accounts differ only by case.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dupes = DB::table('users')->selectRaw('lower(email) as e, count(*) as n')->groupByRaw('lower(email)')->havingRaw('count(*) > 1')->pluck('e');
        if ($dupes->isNotEmpty()) {
            throw new RuntimeException('Accounts that differ only by email case must be merged first: '.$dupes->implode(', '));
        }

        DB::table('users')->whereRaw('email <> lower(email)')->update(['email' => DB::raw('lower(email)')]);
        DB::table('org_invites')->whereRaw('email <> lower(email)')->update(['email' => DB::raw('lower(email)')]);
        DB::table('password_reset_tokens')->whereRaw('email <> lower(email)')->delete();

        DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');
    }
};
