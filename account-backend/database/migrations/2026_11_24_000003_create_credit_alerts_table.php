<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Usage alerts sent (once per owner, credit month and threshold). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('owner_key', 120); // org:{id} or user:{id}
            $table->string('period', 10);
            $table->unsignedSmallInteger('threshold');
            $table->unsignedInteger('recipients')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['owner_key', 'period', 'threshold']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_alerts');
    }
};
