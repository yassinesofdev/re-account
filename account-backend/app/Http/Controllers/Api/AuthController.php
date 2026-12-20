<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureLoginSessionActive;
use App\Models\LoginSession;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use App\Services\EmailVerificationGate;
use App\Services\LoginSessionService;
use App\Services\OrgService;
use App\Services\Places;
use App\Services\TokenService;
use App\Support\TenantRedirect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly TokenService $tokens,
        private readonly OrgService $orgs,
        private readonly LoginSessionService $loginSessions,
        private readonly Places $places,
        private readonly EmailVerificationGate $verification,
    ) {}

    /**
     * GET auth/redirect-origins (public): where RE-Account's login may send people back to with an
     * absolute `?next=`: the origins of every active product's callback, plus tenant templates
     * (`http://{tenant}.<domain>:port`). Relative paths need no check. → {origins, tenant_templates}
     */
    public function redirectOrigins()
    {
        $products = Product::where('is_active', true)->get(['redirect_url', 'tenant_redirect_url']);
        $origin = fn (?string $url) => $url && ($p = parse_url($url)) && isset($p['scheme'], $p['host'])
            ? $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '')
            : null;

        return response()->json([
            'origins' => $products->map(fn ($p) => $origin($p->redirect_url))->filter()->unique()->values(),
            'tenant_templates' => $products->filter(fn ($p) => TenantRedirect::isValidTemplate($p->tenant_redirect_url))
                ->map(fn ($p) => preg_replace('#^(https?://\{tenant\}\.[^/]+).*$#', '$1', $p->tenant_redirect_url))->unique()->values(),
        ]);
    }

    /** Emails are case-insensitive: lowercase + trim before validation and lookups. */
    private function normalizeEmailInput(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($request->input('email'))]);
        }
    }

    public function register(Request $request)
    {
        $this->normalizeEmailInput($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'handoff_session' => ['nullable', 'string'],
            'org_id' => ['nullable', 'string', 'uuid'],
        ]);

        $product = $this->resolveProductFromHandoffSession($data['handoff_session'] ?? null);

        // A new account is never a super admin: don't create it just to refuse it.
        if ($product?->super_admin_only) {
            return $this->notSuperAdmin($product);
        }

        $user = $this->auth->register($data, $product);

        Auth::login($user);
        $request->session()->regenerate();
        $sid = $this->loginSessions->start($user, $request)->getKey();

        return $this->respondWithHandoffOrUser($user, $data['handoff_session'] ?? null, $data['org_id'] ?? null, $sid);
    }

    public function login(Request $request)
    {
        $this->normalizeEmailInput($request);

        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'handoff_session' => ['nullable', 'string'],
            'org_id' => ['nullable', 'string', 'uuid'],
        ]);

        if (! Auth::attempt(['email' => $data['email'], 'password' => $data['password']])) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        /** @var User $user */
        $user = Auth::user();

        // Suspended by a super admin (admin-accounts.md): no sign-in anywhere.
        if ($user->isSuspended()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'message' => 'This account is suspended. Contact support if you think this is a mistake.',
                'code' => 'account_suspended',
            ], 403);
        }

        $request->session()->regenerate();

        // A new sign-in: signs out the user's oldest sessions beyond max_sessions_per_user
        // (default 1: the previous device), products included (.project/plans/single-session.md).
        $sid = $this->loginSessions->start($user, $request)->getKey();

        // Login with a handoff (older clients): no place given = the address it came from.
        $orgId = $data['org_id'] ?? $this->tenantFromHandoffSession($data['handoff_session'] ?? null)?->id;

        return $this->respondWithHandoffOrUser($user, $data['handoff_session'] ?? null, $orgId, $sid);
    }

    /**
     * GET auth/handoff/places?handoff_session= (signed in): the place picker after sign-in.
     * → {places: [{type: personal|org, id, name, slug, logo_url, brand_color, available, reason}],
     *    selected: null (Personal) | org id, came_from: {id, name, slug, member: bool} | null}
     * selected = the org whose address the sign-in came from when the user can open the product
     * there, else Personal. reason: no_product_access · org_suspended · not_super_admin.
     */
    public function handoffPlaces(Request $request, Places $places)
    {
        // Unverified email (Admin → Security): the page shows "verify your email" instead.
        if ($this->verification->blocks($request->user())) {
            return $this->verification->refusal($request->user());
        }

        $data = $request->validate(['handoff_session' => ['required', 'string']]);
        $payload = $this->tokens->decode($data['handoff_session']);
        abort_if(! $payload || ($payload['purpose'] ?? null) !== 'handoff_session', 422, 'Invalid or expired handoff session.');
        $product = Product::where('slug', $payload['product'])->first();
        abort_if(! $product, 422, 'Invalid or expired handoff session.');

        $list = $places->for($request->user(), $product);
        $from = ($payload['tenant_org_id'] ?? null) ? Organization::find($payload['tenant_org_id']) : null;
        $fromPlace = $from ? collect($list)->firstWhere('id', $from->id) : null;

        return response()->json([
            'places' => $list,
            'selected' => $fromPlace && $fromPlace['available'] ? $from->id : null,
            'came_from' => $from ? ['id' => $from->id, 'name' => $from->name, 'slug' => $from->slug, 'member' => $fromPlace !== null] : null,
        ]);
    }

    public function logout(Request $request)
    {
        // Signing out of RE-Account signs this sign-in out of every product too.
        $this->loginSessions->revoke($request->session()->get(LoginSessionService::SESSION_KEY), LoginSession::LOGOUT);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request)
    {
        return response()->json(['user' => $request->user()]);
    }

    public function verifyEmail(string $token)
    {
        if (! $this->auth->verifyEmail($token)) {
            return response()->json(['message' => 'This verification link is invalid or has expired.'], 422);
        }

        return response()->json(['message' => 'Email verified successfully.']);
    }

    public function resendVerification(Request $request)
    {
        $user = $request->user();

        if ($user->email_verified_at) {
            return response()->json(['message' => 'Email already verified.']);
        }

        $this->auth->sendVerificationEmail($user);

        return response()->json(['message' => 'Verification email sent.']);
    }

    public function forgotPassword(Request $request)
    {
        $this->normalizeEmailInput($request);

        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $this->auth->sendPasswordResetLink($data['email']);

        return response()->json(['message' => 'If an account exists for that email, a reset link has been sent.']);
    }

    public function resetPassword(Request $request)
    {
        $this->normalizeEmailInput($request);

        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! $this->auth->resetPassword($data['email'], $data['token'], $data['password'])) {
            throw ValidationException::withMessages([
                'token' => ['This password reset link is invalid or has expired.'],
            ]);
        }

        return response()->json(['message' => 'Password reset successfully.']);
    }

    public function handoff(Request $request)
    {
        $data = $request->validate([
            'product' => ['required', 'string'],
            'redirect' => ['required', 'url'],
        ]);

        $product = Product::where('slug', $data['product'])->where('is_active', true)->first();

        if (! $product) {
            return response()->json(['message' => 'Unknown or inactive product.'], 404);
        }

        // The product's own callback (prefix match), or a tenant host built from its
        // tenant template with an existing org slug. A tenant redirect binds the
        // sign-in to that org (see respondWithHandoffOrUser).
        $tenant = null;

        if (! str_starts_with($data['redirect'], rtrim($product->redirect_url, '/'))) {
            $tenant = TenantRedirect::organization($product->tenant_redirect_url, $data['redirect']);

            if (! $tenant) {
                return response()->json(['message' => 'Redirect URL is not registered for this product.'], 422);
            }
        }

        $handoffSession = $this->tokens->issueGenericToken([
            'purpose' => 'handoff_session',
            'product' => $product->slug,
            'redirect' => $data['redirect'],
            'tenant_org_id' => $tenant?->id,
        ]);

        return response()->json([
            'handoff_session' => $handoffSession,
            'product' => [
                'name' => $product->name,
                'slug' => $product->slug,
                'super_admin_only' => $product->super_admin_only,
            ],
            // Set when the sign-in is bound to one organization (its sub-domain): the
            // UI shows it and offers no Personal/org choice.
            'tenant' => $tenant ? self::tenantProfile($tenant) : null,
        ]);
    }

    public function handoffComplete(Request $request)
    {
        $data = $request->validate([
            'handoff_session' => ['required', 'string'],
            'org_id' => ['nullable', 'string', 'uuid'],
        ]);

        // Cookie sessions always carry their sid (login.session refuses ones without). A non-cookie
        // login (Sanctum token) has none, so this sign-in starts one.
        $sid = $request->hasSession() ? $request->session()->get(LoginSessionService::SESSION_KEY) : null;
        $sid ??= $this->loginSessions->start($request->user(), $request)->getKey();

        return $this->respondWithHandoffOrUser($request->user(), $data['handoff_session'], $data['org_id'] ?? null, $sid);
    }

    private function notSuperAdmin(Product $product)
    {
        return response()->json([
            'message' => "{$product->name} is only available to RE-Account super admins.",
            'code' => 'not_super_admin',
            'product' => ['slug' => $product->slug, 'name' => $product->name],
        ], 403);
    }

    private function notOrgMember(Organization $org)
    {
        return response()->json([
            'message' => "You're not a member of {$org->name}.",
            'code' => 'not_org_member',
            'organization' => self::tenantProfile($org),
        ], 403);
    }

    /** Public branding of the org a tenant-bound sign-in is for. */
    private static function tenantProfile(Organization $org): array
    {
        return [
            'id' => $org->id,
            'name' => $org->name,
            'slug' => $org->slug,
            'logo_url' => $org->logo_url,
            'brand_color' => $org->brand_color,
        ];
    }

    private function tenantFromHandoffSession(?string $handoffSession): ?Organization
    {
        $payload = $handoffSession ? $this->tokens->decode($handoffSession) : null;
        $orgId = is_array($payload) && ($payload['purpose'] ?? null) === 'handoff_session' ? ($payload['tenant_org_id'] ?? null) : null;

        return $orgId ? Organization::find($orgId) : null;
    }

    private function resolveProductFromHandoffSession(?string $handoffSession): ?Product
    {
        if (! $handoffSession) {
            return null;
        }

        $payload = $this->tokens->decode($handoffSession);

        if (! $payload || ($payload['purpose'] ?? null) !== 'handoff_session') {
            return null;
        }

        return Product::where('slug', $payload['product'])->first();
    }

    private function respondWithHandoffOrUser(User $user, ?string $handoffSession, ?string $orgId, ?string $sid = null)
    {
        if (! $handoffSession) {
            return response()->json(['user' => $user]);
        }

        $payload = $this->tokens->decode($handoffSession);

        if (! $payload || ($payload['purpose'] ?? null) !== 'handoff_session') {
            return response()->json(['message' => 'Invalid or expired handoff session.'], 422);
        }

        $product = Product::where('slug', $payload['product'])->first();

        // A verified email is needed to open a product (Admin → Security; super admins exempt).
        if ($this->verification->blocks($user)) {
            return $this->verification->refusal($user);
        }

        // Super-admin-only products (re-data): no plans/seats, just the flag.
        if ($product?->super_admin_only && ! $user->is_super_admin) {
            return $this->notSuperAdmin($product);
        }

        if (! $product) {
            return response()->json(['message' => 'Invalid or expired handoff session.'], 422);
        }

        // The place (sign-in redesign 2026-11-29): org_id = that org, none = Personal, whatever
        // address the sign-in started from. Super-admin-only products have no org places.
        $membership = null;

        if ($orgId && ! $product->super_admin_only) {
            $membership = OrgMember::with('organization')->where('org_id', $orgId)->where('user_id', $user->id)->first();

            if (! $membership) {
                $org = Organization::find($orgId);

                return $org ? $this->notOrgMember($org) : response()->json(['message' => 'Unknown organization.'], 422);
            }
        }

        // A suspended org (admin-accounts.md): no product use in its context; personal still works.
        if ($membership?->organization?->isSuspended()) {
            return response()->json([
                'message' => "{$membership->organization->name} is suspended. Contact support, or continue personally.",
                'code' => 'org_suspended',
                'organization' => ['id' => $membership->org_id, 'name' => $membership->organization->name, 'slug' => $membership->organization->slug],
            ], 403);
        }

        // Org context needs a seat for this product in that org. Personal context is open.
        // Super admins open every product without a seat or plan (owner 2026-12-03).
        if ($membership && ! $product?->super_admin_only && ! $user->is_super_admin) {
            if (! $product || ! $this->orgs->hasProductAccess($membership->org_id, $user->id, $product)) {
                $productName = $product->name ?? $payload['product'];
                $orgName = $membership->organization->name;

                return response()->json([
                    'message' => "You don't have access to {$productName} in {$orgName}. Ask your organization admin.",
                    'code' => 'no_product_access',
                    'product' => ['slug' => $payload['product'], 'name' => $productName],
                    'organization' => ['id' => $membership->org_id, 'name' => $orgName, 'slug' => $membership->organization->slug],
                ], 403);
            }
        }

        // No login session (shouldn't happen behind login.session): products would refuse the token.
        if (! $sid) {
            return EnsureLoginSessionActive::revokedResponse('unknown');
        }

        $token = $this->tokens->issueHandoffToken($user, $payload['product'], $membership, $sid);

        // Delivered only to the chosen place's own address (Personal → base, org → its host).
        $redirect = $this->places->redirectFor($product, $payload['redirect'], $payload['tenant_org_id'] ?? null, $membership?->organization);
        $separator = str_contains($redirect, '?') ? '&' : '?';

        return response()->json([
            'redirect_url' => $redirect.$separator.'token='.$token,
        ]);
    }
}
