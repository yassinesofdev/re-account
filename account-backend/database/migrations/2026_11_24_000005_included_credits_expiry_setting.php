<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly (included) credits get the same expiry choices as bought ones:
 * setting included_credits_expiry {mode: month_end|months|never, months} replaces the
 * included_credits_reset_monthly boolean (on → month_end, off → never). Included credits granted
 * in "months" mode are lots too, so lots get a bucket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_lots', function (Blueprint $table) {
            $table->string('bucket', 16)->default('purchased')->after('wallet_id');
        });

        $old = DB::table('settings')->where('key', 'included_credits_reset_monthly')->first();
        if ($old) {
            $on = json_decode((string) $old->value, true);
            DB::table('settings')->updateOrInsert(
                ['key' => 'included_credits_expiry'],
                ['value' => json_encode(['mode' => $on === false ? 'never' : 'month_end', 'months' => null]), 'updated_by' => $old->updated_by, 'created_at' => now(), 'updated_at' => now()],
            );
            DB::table('settings')->where('key', 'included_credits_reset_monthly')->delete();
        }
    }

    public function down(): void
    {
        $new = DB::table('settings')->where('key', 'included_credits_expiry')->first();
        if ($new) {
            $mode = json_decode((string) $new->value, true)['mode'] ?? 'month_end';
            DB::table('settings')->updateOrInsert(
                ['key' => 'included_credits_reset_monthly'],
                ['value' => json_encode($mode === 'month_end'), 'created_at' => now(), 'updated_at' => now()],
            );
            DB::table('settings')->where('key', 'included_credits_expiry')->delete();
        }
        Schema::table('credit_lots', fn (Blueprint $table) => $table->dropColumn('bucket'));
    }
};
