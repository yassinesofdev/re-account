<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** My details (2026-12-08): the person's own website (products read it in `person`, in any place). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_brands', function (Blueprint $table) {
            $table->string('website')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_brands', function (Blueprint $table) {
            $table->dropColumn('website');
        });
    }
};
