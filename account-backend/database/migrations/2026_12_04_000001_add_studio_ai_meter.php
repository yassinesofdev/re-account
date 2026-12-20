<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Studio AI usage counts in credits (owner 2026-12-04). When Admin → Credits has saved its own
 * meters, the new default `studio.ai` meter would never show, so add it to the saved row once,
 * only when missing (an existing studio.ai, edited or not, is left alone). No saved row → the
 * config default already includes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $row = DB::table('settings')->where('key', 'meters')->first();
        if (! $row) {
            return;
        }

        $meters = json_decode((string) $row->value, true);
        if (! is_array($meters) || array_key_exists('studio.ai', $meters)) {
            return;
        }

        // Read as an array: "studio.ai" contains a dot, so config() dot-paths can't reach it.
        $meters['studio.ai'] = config('credits.defaults.meters')['studio.ai'];
        DB::table('settings')->where('key', 'meters')->update(['value' => json_encode($meters), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Kept: the meter may have been edited or used since.
    }
};
