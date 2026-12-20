<?php

namespace App\Services;

use App\Models\OrgMember;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Support\TenantRedirect;

/**
 * Places (.project/plans: sign-in redesign 2026-11-29): one account, and Personal plus each org
 * the user belongs to are *places* they open a product in. Each place has its own address:
 * Personal = the product's base callback (products.redirect_url, e.g. app.<domain>), an org =
 * its tenant callback (products.tenant_redirect_url with the org's slug, e.g. <slug>.<domain>),
 * or the base callback when the product has no tenant template. The handoff JWT is only ever
 * delivered to the chosen place's own address, and the product's callback there still checks
 * the identity belongs to that host (org session ↔ its host).
 */
class Places
{
    public function __construct(private readonly OrgService $orgs) {}

    /**
     * Personal + every org of the user, with whether this product can be opened there.
     * reason: null, no_product_access (no seat), org_suspended, not_super_admin (re-data),
     * no_personal_plan (Personal, for products with personal_requires_plan, e.g. Studio).
     *
     * @return list<array{type: string, id: ?string, name: string, slug: ?string, logo_url: ?string, brand_color: ?string, available: bool, reason: ?string}>
     */
    public function for(User $user, Product $product): array
    {
        // Super-admin-only products (re-data) have no org places.
        if ($product->super_admin_only) {
            return [self::personal($user->is_super_admin ? null : 'not_super_admin')];
        }

        // Some products (Studio) open in Personal only with a personal plan: say so in the picker, so a
        // "Personal" choice or ?place=personal link doesn't land on the product's no-access page.
        $personalReason = $product->personal_requires_plan && ! $user->is_super_admin
            && ! $user->subscriptionFor($product)?->isEntitled() ? 'no_personal_plan' : null;
        $places = [self::personal($personalReason)];
        $memberships = OrgMember::with('organization')->where('user_id', $user->id)->get()
            ->filter(fn (OrgMember $m) => $m->organization)
            ->sortBy(fn (OrgMember $m) => mb_strtolower($m->organization->name));

        foreach ($memberships as $m) {
            $org = $m->organization;
            $reason = match (true) {
                $org->isSuspended() => 'org_suspended',
                // Super admins open every product without a seat (owner 2026-12-03).
                ! $user->is_super_admin && ! $this->orgs->hasProductAccess($org->id, $user->id, $product) => 'no_product_access',
                default => null,
            };
            $places[] = [
                'type' => 'org',
                'id' => $org->id,
                'name' => $org->name,
                'slug' => $org->slug,
                'logo_url' => $org->logo_url,
                'brand_color' => $org->brand_color,
                'available' => $reason === null,
                'reason' => $reason,
            ];
        }

        // No org can open it either: keep Personal choosable, so the person reaches the product's own
        // "get it" page instead of a picker with nothing to pick.
        if ($personalReason !== null && ! collect($places)->contains(fn ($p) => $p['available'])) {
            $places[0]['available'] = true;
        }

        return array_values($places);
    }

    /**
     * Where the handoff token goes for the chosen place. The original redirect when the user
     * stays on the address they came from (same org, or Personal from the base address);
     * otherwise the chosen place's own callback.
     */
    public function redirectFor(Product $product, string $originalRedirect, ?string $cameFromOrgId, ?Organization $target): string
    {
        if (($target?->id) === $cameFromOrgId) {
            return $originalRedirect;
        }
        if ($target && TenantRedirect::isValidTemplate($product->tenant_redirect_url)) {
            return TenantRedirect::build($product->tenant_redirect_url, $target->slug);
        }

        return $product->redirect_url;
    }

    private static function personal(?string $reason): array
    {
        return [
            'type' => 'personal', 'id' => null, 'name' => 'Personal', 'slug' => null,
            'logo_url' => null, 'brand_color' => null, 'available' => $reason === null, 'reason' => $reason,
        ];
    }
}
