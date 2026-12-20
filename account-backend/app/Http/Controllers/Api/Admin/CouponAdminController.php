<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Coupons\CouponSync;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin → Coupons (our DB is the master copy; Sync pushes to Stripe) and
 * Admin → Users / Orgs: apply a coupon to an existing subscription, and the
 * Partner / Demo label.
 */
class CouponAdminController extends Controller
{
    public const LABELS = ['partner', 'demo'];

    public function __construct(
        private readonly CouponSync $sync,
        private readonly BillingService $billing,
    ) {}

    public function index()
    {
        return response()->json(['coupons' => Coupon::orderByDesc('created_at')->get()]);
    }

    public function store(Request $request)
    {
        $coupon = new Coupon;
        $this->fill($coupon, $request);

        return response()->json(['coupon' => $coupon->fresh()], 201);
    }

    public function update(Request $request, Coupon $coupon)
    {
        $this->fill($coupon, $request);

        return response()->json(['coupon' => $coupon->fresh()]);
    }

    public function stripeSync(Coupon $coupon)
    {
        return response()->json(['coupon' => $this->sync->sync($coupon)->fresh()]);
    }

    public function destroy(Coupon $coupon)
    {
        if ($coupon->redemptions()->exists()) {
            throw ValidationException::withMessages(['coupon' => 'This coupon has been used; deactivate it instead.']);
        }
        if ($coupon->stripe_coupon_id && $this->billing->isAvailable()) {
            $this->sync->sync($coupon->forceFill(['is_active' => false])); // deactivates the code
        }
        $coupon->delete();

        return response()->json(['message' => 'Coupon deleted.']);
    }

    /** POST admin/users/{user}/coupon or admin/orgs/{org}/coupon {coupon_id, product_id} */
    public function applyToUser(Request $request, User $user)
    {
        return $this->apply($request, $user);
    }

    public function applyToOrg(Request $request, Organization $org)
    {
        return $this->apply($request, $org);
    }

    /** PUT admin/users/{user}/label | admin/orgs/{org}/label {label: partner|demo|null} */
    public function labelUser(Request $request, User $user)
    {
        $user->forceFill(['label' => $this->label($request)])->save();

        return response()->json(['label' => $user->label]);
    }

    public function labelOrg(Request $request, Organization $org)
    {
        $org->forceFill(['label' => $this->label($request)])->save();

        return response()->json(['label' => $org->label]);
    }

    private function apply(Request $request, User|Organization $subject)
    {
        $data = $request->validate([
            'coupon_id' => ['required', 'uuid', 'exists:coupons,id'],
            'product_id' => ['required', 'uuid', 'exists:products,id'],
        ]);
        $coupon = Coupon::findOrFail($data['coupon_id']);
        $product = Product::findOrFail($data['product_id']);

        if (! $coupon->forSubscriptions()) {
            throw ValidationException::withMessages(['coupon_id' => 'This coupon is for credit packs only.']);
        }
        $row = $subject->subscriptionFor($product);
        if (! $row?->is_paid) {
            throw ValidationException::withMessages(['product_id' => 'There is no paid subscription for this product.']);
        }
        $this->billing->assertAvailable();
        $this->sync->sync($coupon);

        return response()->json(['subscription' => $this->billing->present($this->billing->applyCoupon($row, $coupon->fresh(), $request->user(), 'admin'))]);
    }

    private function label(Request $request): ?string
    {
        return $request->validate(['label' => ['present', 'nullable', Rule::in(self::LABELS)]])['label'];
    }

    private function fill(Coupon $coupon, Request $request): void
    {
        $id = $coupon->exists ? $coupon->id : null;
        $data = $request->validate([
            'code' => [$id ? 'sometimes' : 'required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique('coupons', 'code')->ignore($id)],
            'name' => [$id ? 'sometimes' : 'required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'percent_off' => array_filter(['nullable', 'numeric', 'gt:0', 'max:100', $id ? null : 'required_without:amount_off_cents']),
            'amount_off_cents' => array_filter(['nullable', 'integer', 'min:1', $id ? null : 'required_without:percent_off']),
            'duration' => [$id ? 'sometimes' : 'required', Rule::in(Coupon::DURATIONS)],
            'duration_in_months' => ['nullable', 'integer', 'min:1', 'max:120', 'required_if:duration,repeating'],
            'scope' => ['sometimes', Rule::in(Coupon::SCOPES)],
            'applies_to' => ['sometimes', Rule::in(Coupon::APPLIES_TO)],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['uuid', 'exists:products,id'],
            'plan_ids' => ['nullable', 'array'],
            'plan_ids.*' => ['uuid', 'exists:plans,id'],
            'credit_packs' => ['nullable', 'array'],
            'credit_packs.*' => ['integer', 'min:1'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'is_active' => ['sometimes', 'boolean'],
            'require_card' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('percent_off', $data) && $data['percent_off'] !== null) {
            $data['amount_off_cents'] = null;
        } elseif (! empty($data['amount_off_cents'])) {
            $data['percent_off'] = null;
        }
        if (isset($data['duration']) && $data['duration'] !== 'repeating') {
            $data['duration_in_months'] = null;
        }
        foreach (['product_ids', 'plan_ids', 'credit_packs'] as $k) {
            if (array_key_exists($k, $data) && $data[$k] === []) {
                $data[$k] = null;
            }
        }

        $coupon->fill($data);
        // Default "Require a card" (owner): on for once/repeating, off for forever, unless set.
        if (! array_key_exists('require_card', $data) && ! $coupon->exists) {
            $coupon->require_card = ($coupon->duration ?? 'once') !== 'forever';
        }
        if ($coupon->amount_off_cents !== null && ! $coupon->currency) {
            $coupon->currency = app(Settings::class)->currency();
        }
        $coupon->save();
    }
}
