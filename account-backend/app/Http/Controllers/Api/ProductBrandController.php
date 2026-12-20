<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthenticatesProduct;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\User;
use App\Services\Brand\BrandKit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * GET product/brand?product=&user_id=&org_id= (X-Product-Secret) → the brand kit for the place the
 * user is in: the org's (org_id given; the user must be a member) or their personal brand.
 * {context, name, tagline, colors{primary, secondary}, font{key, label}|null, logo{url, path}|null,
 *  photo{url, path}|null, contact{phone, email, website}, license{type, label, number, expires_on?}|null,
 *  profession{key, label}|null, handle|null, person{…}, updated_at}
 * person (both places) = the user's own details from their profile (My details): {name,
 *  photo{url, path}|null, phone, email, website, handle, profession{key, label}|null,
 *  license{type: brn, label, number, expires_on}|null}. In an org place the top level stays the
 *  org's look + company contact; `person` is who is making the thing.
 * Personal: profession = "What you do" (config/brand.php); license = BRN only when the profession is
 * broker and a BRN is saved (+ expires_on, Y-m-d or null; not DLD-verified); handle = social handle
 * without @. Org: license = RERA ORN when set; top-level profession and handle are null (see person).
 * Errors 422 {code}: unknown_user · unknown_org · not_org_member.
 */
class ProductBrandController extends Controller
{
    use AuthenticatesProduct;

    public function show(Request $request, BrandKit $brand)
    {
        $data = $request->validate([
            'product' => ['required', 'string'],
            'user_id' => ['required', 'string'],
            'org_id' => ['nullable', 'string'],
        ]);
        $this->product($request, $data['product']);

        $user = Str::isUuid($data['user_id']) ? User::find($data['user_id']) : null;
        if (! $user) {
            return response()->json(['message' => 'Unknown user.', 'code' => 'unknown_user'], 422);
        }
        if (empty($data['org_id'])) {
            return response()->json($brand->forUser($user));
        }
        $org = Str::isUuid($data['org_id']) ? Organization::find($data['org_id']) : null;
        if (! $org) {
            return response()->json(['message' => 'Unknown organization.', 'code' => 'unknown_org'], 422);
        }
        if (! OrgMember::where('org_id', $org->id)->where('user_id', $user->id)->exists()) {
            return response()->json(['message' => 'The user is not a member of this organization.', 'code' => 'not_org_member'], 422);
        }

        return response()->json($brand->forOrg($org, $user));
    }
}
