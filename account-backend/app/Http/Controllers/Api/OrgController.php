<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesOrganization;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Policies\OrganizationPolicy;
use App\Rules\OrgSlug;
use App\Services\AdminAudit;
use App\Services\Billing\BillingService;
use App\Services\Brand\BrandKit;
use App\Services\OrgService;
use App\Support\OrgSubdomain;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrgController extends Controller
{
    use ResolvesOrganization;

    public function __construct(
        private readonly OrgService $orgs,
        private readonly BillingService $billing,
    ) {}

    public function index(Request $request)
    {
        $organizations = $request->user()->organizations()->withCount('users as member_count')->get();

        return response()->json(['organizations' => $organizations]);
    }

    /**
     * Live check for the create-org "Your address" field. `reason`: invalid
     * (not a DNS label) · reserved (config/subdomains.php) · taken · null.
     * `suggestion` is a free slug derived from the input (null when available).
     */
    public function slugAvailability(Request $request)
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:255'],
        ]);

        $slug = $data['slug'];

        $reason = match (true) {
            ! OrgSubdomain::isDnsSafe($slug) => 'invalid',
            OrgSubdomain::isReserved($slug) => 'reserved',
            Organization::where('slug', $slug)->exists() => 'taken',
            default => null,
        };

        return response()->json([
            'slug' => $slug,
            'available' => $reason === null,
            'reason' => $reason,
            'suggestion' => $reason === null ? null : $this->orgs->uniqueSlug($slug),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            // Omitted → generated from the name (OrgService::uniqueSlug).
            'slug' => ['nullable', 'string', new OrgSlug, 'unique:organizations,slug'],
            'logo_url' => ['nullable', 'url'],
        ]);

        $org = $this->orgs->createOrganization($request->user(), $data['name'], $data['slug'] ?? null, $data['logo_url'] ?? null);

        return response()->json(['organization' => $org], 201);
    }

    public function show(Request $request, string $slug)
    {
        $org = $this->resolveOrg($request, $slug);
        $role = $this->orgs->membershipFor($org, $request->user())?->role;

        return response()->json([
            'organization' => $org->loadCount('users as member_count'),
            'my_role' => $role,
            'permissions' => OrganizationPolicy::permissionsFor($role, $org),
            // The caller's products here, opened on the org's host (none while suspended).
            'my_products' => $org->isSuspended() ? [] : $this->orgs->memberProducts($org, $request->user()),
        ]);
    }

    /**
     * Organization settings (owner + admins). Every field is optional, so the
     * settings form can send the whole object or a single field.
     */
    public function update(Request $request, string $slug)
    {
        $org = $this->resolveOrg($request, $slug, 'update');

        // Standard SaaS nicety: "acme.ae" → "https://acme.ae".
        $website = $request->input('website');
        if (is_string($website) && $website !== '' && ! preg_match('#^https?://#i', $website)) {
            $request->merge(['website' => 'https://'.$website]);
        }

        // Only a changed slug must pass the subdomain rules; a legacy slug sent back unchanged is fine.
        $slugRules = ['sometimes', 'required', 'string', Rule::unique('organizations', 'slug')->ignore($org->id)];
        if ($request->input('slug') !== $org->slug) {
            $slugRules[] = new OrgSlug;
        }

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => $slugRules,
            'logo_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'website' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9][0-9 ()\-]{5,30}$/'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'orn' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{1,20}$/', Rule::unique('organizations', 'orn')->ignore($org->id)],
            'trade_license_number' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9][A-Za-z0-9\/\- ]*$/'],
            'timezone' => ['sometimes', 'required', 'string', 'timezone:all'],
            'brand_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            // Brand kit (owner 2026-12-03): products read it via GET product/brand.
            'brand_secondary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand_font' => ['sometimes', 'nullable', 'string', app(BrandKit::class)->fontRule()],
            'brand_tagline' => ['sometimes', 'nullable', 'string', 'max:120'],
        ], [
            'phone.regex' => 'Enter a valid phone number, e.g. +971 4 123 4567.',
            'orn.regex' => 'The ORN must contain digits only.',
            'orn.unique' => 'Another organization is already registered with this ORN.',
            'trade_license_number.regex' => 'Use letters, digits, spaces, "-" or "/" only.',
            'brand_color.regex' => 'Use a hex colour like #10B981.',
            'brand_secondary_color.regex' => 'Use a hex colour like #10B981.',
        ]);

        foreach (['brand_color', 'brand_secondary_color'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = strtoupper($data[$k]);
            }
        }

        $before = $org->only(array_keys($data));
        $org->fill($data)->save();
        $changed = array_keys(array_diff_assoc(array_map('strval', $org->only(array_keys($data))), array_map('strval', $before)));
        if ($changed) {
            app(AdminAudit::class)->org('org.settings_updated', $org, array_intersect_key($before, array_flip($changed)), $org->only($changed));
        }

        return response()->json(['organization' => $org->fresh()->loadCount('users as member_count')]);
    }

    /**
     * Upload a logo (owner + admins). Same pattern as the profile avatar.
     */
    public function uploadLogo(Request $request, string $slug)
    {
        $org = $this->resolveOrg($request, $slug, 'update');

        $request->validate([
            'logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        $path = $request->file('logo')->store('org-logos', 'public');
        $before = $org->logo_url;
        $org->forceFill(['logo_url' => asset('storage/'.$path)])->save();
        app(AdminAudit::class)->org('org.logo_updated', $org, ['logo_url' => $before], ['logo_url' => $org->logo_url]);

        return response()->json(['organization' => $org->fresh()->loadCount('users as member_count')]);
    }

    public function destroy(Request $request, string $slug)
    {
        $org = $this->resolveOrg($request, $slug, 'delete');

        // Paid subscriptions are canceled in Stripe right away, no refund.
        $this->billing->cancelForDeletion($org);

        $org->delete();

        return response()->json(['message' => 'Organization deleted.']);
    }
}
