<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only record of every super-admin write (.project/plans/admin-accounts.md).
 * Rows are never updated or deleted (App\Models\AdminAuditLog refuses both).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            // Kept when the admin is deleted later (no FK): the log must outlive accounts.
            $table->uuid('actor_id')->nullable()->index();
            $table->string('actor_email')->nullable();
            $table->string('action', 64)->index();
            $table->string('target_type', 32)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
    }
};
