<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Product roles (e.g. Intelligence manager/agent) move into each product
 * (.project/plans/app-roles.md, owner 2026-11-29). Before dropping the role columns, every
 * member's current product role is copied to `legacy_product_roles`, which products import
 * from (GET api/product/legacy-roles; Intelligence: `php artisan roles:import`). The copy stays
 * until the products confirm the import; a later migration can drop it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_product_roles', function (Blueprint $table) {
            $table->uuid('org_id');
            $table->uuid('user_id');
            $table->uuid('product_id');
            $table->string('product_slug');
            $table->string('role', 64);
            $table->timestamp('copied_at')->useCurrent();
            $table->primary(['org_id', 'user_id', 'product_id']);
            $table->index('product_slug');
        });

        if (Schema::hasColumn('org_member_products', 'role')) {
            DB::table('org_member_products as omp')
                ->join('products as p', 'p.id', '=', 'omp.product_id')
                ->whereNotNull('omp.role')
                ->orderBy('omp.org_id')
                ->select(['omp.org_id', 'omp.user_id', 'omp.product_id', 'p.slug', 'omp.role'])
                ->chunk(500, function ($rows) {
                    DB::table('legacy_product_roles')->insert($rows->map(fn ($r) => [
                        'org_id' => $r->org_id, 'user_id' => $r->user_id, 'product_id' => $r->product_id,
                        'product_slug' => $r->slug, 'role' => $r->role, 'copied_at' => now(),
                    ])->all());
                });
        }

        Schema::table('org_member_products', fn (Blueprint $t) => $t->dropColumn('role'));
        Schema::table('org_invite_products', fn (Blueprint $t) => $t->dropColumn('role'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('roles'));
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->jsonb('roles')->nullable());
        Schema::table('org_member_products', fn (Blueprint $t) => $t->string('role', 64)->nullable());
        Schema::table('org_invite_products', fn (Blueprint $t) => $t->string('role', 64)->nullable());

        foreach (DB::table('legacy_product_roles')->get() as $r) {
            DB::table('org_member_products')
                ->where(['org_id' => $r->org_id, 'user_id' => $r->user_id, 'product_id' => $r->product_id])
                ->update(['role' => $r->role]);
        }
        Schema::dropIfExists('legacy_product_roles');
    }
};
