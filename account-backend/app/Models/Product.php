<?php

namespace App\Models;

use App\Support\TenantRedirect;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'slug', 'description', 'redirect_url', 'tenant_redirect_url', 'secret_key', 'is_active', 'super_admin_only', 'personal_requires_plan'])]
#[Hidden(['secret_key'])]
class Product extends Model
{
    use HasFactory, HasUuids;

    protected $attributes = [
        'super_admin_only' => false,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'super_admin_only' => 'boolean',
            // Opens in Personal only with an entitled personal plan (Studio); the place picker says so.
            'personal_requires_plan' => 'boolean',
        ];
    }

    /**
     * Where "Open" sends a user: the product's sign-in callback without its
     * trailing `/auth/callback` (re-intel → …/intelligence). Signing in from
     * there goes through the normal RE-Account handoff.
     */
    public function appUrl(): ?string
    {
        if (! $this->redirect_url) {
            return null;
        }

        return self::stripCallback($this->redirect_url);
    }

    /**
     * Where "Open in <org>" sends a member: the org's own product host (tenant
     * template with the org's slug, e.g. http://acme.re.localsite:3744/studio),
     * or the base address when the product has no tenant template.
     */
    public function appUrlFor(?Organization $org): ?string
    {
        if ($org && TenantRedirect::isValidTemplate($this->tenant_redirect_url)) {
            return self::stripCallback(TenantRedirect::build($this->tenant_redirect_url, $org->slug));
        }

        return $this->appUrl();
    }

    /**
     * The product's sign-in callback for a place: an org → its own host (tenant template with the
     * org's slug), Personal (or no template) → the base callback (redirect_url).
     */
    public function callbackFor(?Organization $org): ?string
    {
        if ($org && TenantRedirect::isValidTemplate($this->tenant_redirect_url)) {
            return TenantRedirect::build($this->tenant_redirect_url, $org->slug);
        }

        return $this->redirect_url ?: null;
    }

    /**
     * "Open" / "Open in <org>" from RE-Account (SSO launch, 2026-12-04): starts the product sign-in
     * for that place, so the user arrives signed in. RE-Account's /auth?product=&redirect=&place=
     * continues straight to the place when they're signed in and can open it there (seat, suspension
     * and the registered-callback rule are checked as for any sign-in), else shows the place picker.
     * The redirect is always one of the product's registered callbacks (callbackFor).
     */
    public function launchUrl(?Organization $org): ?string
    {
        $callback = $this->callbackFor($org);
        if (! $callback) {
            return null;
        }

        return rtrim((string) config('app.frontend_url'), '/').'/auth?'.http_build_query([
            'product' => $this->slug,
            'redirect' => $callback,
            'place' => $org?->id ?? 'personal',
        ]);
    }

    private static function stripCallback(string $redirect): ?string
    {
        $url = preg_replace('#/auth/callback/?$#', '', rtrim($redirect, '?&'));

        return $url !== '' ? $url : null;
    }

    /**
     * @return HasMany<Plan, $this>
     */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }
}
