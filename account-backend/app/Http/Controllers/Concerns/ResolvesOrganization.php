<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Look up an org by slug (404) and authorize the caller against
 * OrganizationPolicy (403 with the policy's message).
 *
 * A suspended org is read-only for its members (owner 2026-12-03): safe methods (GET/HEAD) work,
 * every write gets 403 `{code: org_suspended}`, except leaving and the calls a controller opts in
 * with $allowWhileSuspended (the billing portal, so an owner can pay what's outstanding).
 */
trait ResolvesOrganization
{
    /**
     * @param  string  $ability  an OrganizationPolicy ability (view, update, manageMembers, …)
     */
    protected function resolveOrg(Request $request, string $slug, string $ability = 'view', bool $allowWhileSuspended = false): Organization
    {
        $org = Organization::where('slug', $slug)->firstOrFail();

        Gate::forUser($request->user())->authorize($ability, $org);

        if ($org->isSuspended() && ! $request->isMethodSafe() && $ability !== 'leave' && ! $allowWhileSuspended) {
            abort(response()->json([
                'message' => 'This organization is suspended, so it is read-only. Contact support to restore it.',
                'code' => 'org_suspended',
            ], 403));
        }

        return $org;
    }
}
