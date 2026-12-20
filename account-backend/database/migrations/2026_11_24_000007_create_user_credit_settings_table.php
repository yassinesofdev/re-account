<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A solo user's own credit settings: usage alert thresholds (null = the platform default). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_credit_settings', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->json('alert_thresholds')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_credit_settings');
    }
};
