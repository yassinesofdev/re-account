<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Brand kit (owner 2026-12-03): RE-Account owns it, products read it (GET product/brand).
 * Org brand = the existing org settings (name, logo, brand colour, ORN, phone, contact email,
 * website) + secondary colour, font and tagline. Personal brand (solo users) = user_brands.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('brand_secondary_color', 7)->nullable();
            $table->string('brand_font', 64)->nullable();
            $table->string('brand_tagline', 120)->nullable();
        });

        Schema::create('user_brands', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('display_name')->nullable();   // null = the account name
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();          // null = the account email
            $table->string('brn', 20)->nullable();        // DLD broker registration number (broker card)
            $table->string('logo_url')->nullable();
            $table->string('primary_color', 7)->nullable();
            $table->string('secondary_color', 7)->nullable();
            $table->string('font', 64)->nullable();
            $table->string('tagline', 120)->nullable();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_brand_secondary_hex CHECK (brand_secondary_color IS NULL OR brand_secondary_color ~ '^#[0-9A-Fa-f]{6}$')");
            DB::statement("ALTER TABLE user_brands ADD CONSTRAINT user_brands_colors_hex CHECK ((primary_color IS NULL OR primary_color ~ '^#[0-9A-Fa-f]{6}$') AND (secondary_color IS NULL OR secondary_color ~ '^#[0-9A-Fa-f]{6}$'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_brands');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE organizations DROP CONSTRAINT IF EXISTS organizations_brand_secondary_hex');
        }
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['brand_secondary_color', 'brand_font', 'brand_tagline']);
        });
    }
};
