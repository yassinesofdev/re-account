<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * My brand (2026-12-08): what the person does (config/brand.php professions; only brokers have a
 * BRN), broker card expiry, and a social handle (stored without @). People who already saved a BRN
 * become "broker" so their licence keeps reaching products.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_brands', function (Blueprint $table) {
            $table->string('profession', 32)->nullable();
            $table->date('brn_expires_on')->nullable();
            $table->string('handle', 30)->nullable();     // e.g. Instagram handle, without @
        });

        DB::table('user_brands')->whereNotNull('brn')->whereNull('profession')->update(['profession' => 'broker']);
    }

    public function down(): void
    {
        Schema::table('user_brands', function (Blueprint $table) {
            $table->dropColumn(['profession', 'brn_expires_on', 'handle']);
        });
    }
};
