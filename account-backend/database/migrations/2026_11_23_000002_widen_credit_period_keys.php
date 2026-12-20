<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Credit months can follow a billing date: period keys become YYYY-MM-DD (calendar stays YYYY-MM).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_wallets', fn (Blueprint $t) => $t->string('period', 10)->nullable()->change());
        Schema::table('credit_ledger', fn (Blueprint $t) => $t->string('period', 10)->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('credit_wallets', fn (Blueprint $t) => $t->string('period', 7)->nullable()->change());
        Schema::table('credit_ledger', fn (Blueprint $t) => $t->string('period', 7)->nullable()->change());
    }
};
