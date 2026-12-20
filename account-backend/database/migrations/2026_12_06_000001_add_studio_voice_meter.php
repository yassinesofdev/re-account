<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Studio AI narrator characters count in credits (owner 2026-12-06). When Admin → Credits has saved its own
 * meters, the new default `studio.voice` meter would never show, so add it to the saved row once,
 * only when missing (an existing studio.voice, edited or not, is left alone). No saved row → the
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
        if (! is_array($meters) || array_key_exists('studio.voice', $meters)) {
            return;
        }

        // Read as an array: "studio.voice" contains a dot, so config() dot-paths can't reach it.
        $meters['studio.voice'] = config('credits.defaults.meters')['studio.voice'];
        DB::table('settings')->where('key', 'meters')->update(['value' => json_encode($meters), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Kept: the meter may have been edited or used since.
    }
};
