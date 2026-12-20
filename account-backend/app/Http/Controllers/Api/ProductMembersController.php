<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthenticatesProduct;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * For products that keep their own roles (.project/plans/app-roles.md). X-Product-Secret.
 *
 *   GET product/orgs/{org}/members?product=[&admins=1]  ({org} = id or slug; admins=1 adds owners/admins without a seat)
 *     → {org: {id, slug}, members: [{user_id, name, email, org_role}]}: the org's members who
 *       hold a seat in this product (org_role = RE-Account owner|admin|member, live).
 *   GET product/legacy-roles?product=
 *     → {roles: [{org_id, user_id, role}]}: product roles RE-Account held before they moved into
 *       the product (copied by migration 2026_11_29_000001), for a one-off import.
 */
class ProductMembersController extends Controller
{
    use AuthenticatesProduct;

    public function members(Request $request, string $org)
    {
        $data = $request->validate(['product' => ['required', 'string']]);
        $product = $this->product($request, $data['product']);

        $found = Str::isUuid($org) ? Organization::find($org) : Organization::where('slug', $org)->first();
        abort_if(! $found, 404, 'Organization not found.');

        $seatHolders = OrgMemberProduct::where('org_id', $found->id)->where('product_id', $product->id)->pluck('user_id');
        // ?admins=1 (Studio Trash notices, 2026-12-06): also the org's owners/admins without a seat.
        $withAdmins = $request->boolean('admins');
        $members = OrgMember::with('user:id,name,email')->where('org_id', $found->id)
            ->where(fn ($q) => $q->whereIn('user_id', $seatHolders)->when($withAdmins, fn ($w) => $w->orWhereIn('role', ['owner', 'admin'])))
            ->orderBy('joined_at')->get()
            ->map(fn (OrgMember $m) => [
                'user_id' => $m->user_id,
                'name' => $m->user?->name,
                'email' => $m->user?->email,
                'org_role' => $m->role,
            ])->values();

        return response()->json(['org' => ['id' => $found->id, 'slug' => $found->slug], 'members' => $members]);
    }

    public function legacyRoles(Request $request)
    {
        $data = $request->validate(['product' => ['required', 'string']]);
        $product = $this->product($request, $data['product']);

        $roles = DB::table('legacy_product_roles')->where('product_id', $product->id)
            ->orderBy('org_id')->orderBy('user_id')->get(['org_id', 'user_id', 'role']);

        return response()->json(['roles' => $roles]);
    }
}
