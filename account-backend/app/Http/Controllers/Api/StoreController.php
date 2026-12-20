<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrgMember;
use App\Models\Product;
use App\Services\Billing\BillingService;
use App\Services\OrgService;
use Illuminate\Http\Request;

/**
 * Personal-context store (owner 2026-11-26): every active product the user
 * can buy, with their personal subscription to it. The account itself is not
 * a plan; a product with no personal subscription shows "Buy as solo".
 */
class StoreController extends Controller
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly OrgService $orgs,
    ) {}

    /**
     * GET store → {products: [{id, name, slug, description, app_url, has_personal_plans, subscription,
     * entitled, org_access: [{org_id, org_name, org_slug, app_url}]}], organizations: [{id, name, slug,
     * suspended, products: [{id, name, slug, description, app_url}]}]}. org_access / organizations: where the user
     * has a seat (none in suspended orgs), opened on the org's own host (owner 2026-12-04).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $organizations = OrgMember::with('organization')->where('user_id', $user->id)->get()
            ->map(fn (OrgMember $m) => $m->organization)
            ->filter()
            ->sortBy(fn ($org) => mb_strtolower($org->name))
            ->map(fn ($org) => [
                'id' => $org->id,
                'name' => $org->name,
                'slug' => $org->slug,
                // Suspended orgs open no products (read-only until reactivated).
                'suspended' => $org->isSuspended(),
                'products' => $org->isSuspended() ? [] : $this->orgs->memberProducts($org, $user),
            ])
            ->values();

        $products = Product::query()
            ->where('is_active', true)
            ->where('super_admin_only', false)
            ->withCount(['plans as personal_plans_count' => fn ($q) => $q->where('scope', 'personal')->where('is_active', true)])
            ->orderBy('name')
            ->get()
            ->map(function (Product $product) use ($user, $organizations) {
                $subscription = $user->subscriptionFor($product);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'description' => $product->description,
                    // SSO launch into Personal (Product::launchUrl); org ones come from memberProducts().
                    'app_url' => $product->launchUrl(null),
                    'has_personal_plans' => $product->personal_plans_count > 0,
                    'subscription' => $this->billing->present($subscription),
                    'entitled' => (bool) $subscription?->isEntitled(),
                    'org_access' => $organizations
                        ->map(fn (array $org) => [
                            'org_id' => $org['id'],
                            'org_name' => $org['name'],
                            'org_slug' => $org['slug'],
                            'app_url' => collect($org['products'])->firstWhere('id', $product->id)['app_url'] ?? null,
                            'has' => collect($org['products'])->contains('id', $product->id),
                        ])
                        ->filter(fn (array $a) => $a['has'])
                        ->map(fn (array $a) => array_diff_key($a, ['has' => 0]))
                        ->values(),
                ];
            });

        return response()->json([
            'products' => $products,
            'organizations' => $organizations,
            'billing_portal_available' => $user->stripe_customer_id !== null,
        ]);
    }
}
