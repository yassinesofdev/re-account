<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Roleplay AI and voice minutes count in credits (2026-12-20). When Admin → Credits has saved its own
 * meters, the new default `roleplay.ai` / `roleplay.voice` meters would never show, so add them to the
 * saved row once, only when missing (existing ones, edited or not, are left alone). No saved row →
 * the config default already includes them. Same as 2026_12_04_000001 (studio.ai).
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
        if (! is_array($meters)) {
            return;
        }

        // Read as an array: the keys contain a dot, so config() dot-paths can't reach them.
        $defaults = config('credits.defaults.meters');
        $changed = false;
        foreach (['roleplay.ai', 'roleplay.voice'] as $key) {
            if (! array_key_exists($key, $meters)) {
                $meters[$key] = $defaults[$key];
                $changed = true;
            }
        }
        if ($changed) {
            DB::table('settings')->where('key', 'meters')->update(['value' => json_encode($meters), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Kept: the meters may have been edited or used since.
    }
};
