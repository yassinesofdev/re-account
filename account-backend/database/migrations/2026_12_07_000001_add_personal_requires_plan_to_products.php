<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Products that only open in Personal with a personal plan (Studio: access = super admin, org seat
 * or personal plan). The place picker then shows Personal as unavailable for people without one,
 * and `?place=personal` links don't sign them into a place where the product can't open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->boolean('personal_requires_plan')->default(false);
        });
        DB::table('products')->where('slug', 're-studio')->update(['personal_requires_plan' => true]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn('personal_requires_plan');
        });
    }
};
