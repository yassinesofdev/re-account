<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreditLedgerEntry;
use App\Models\CreditWallet;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Product;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Settings;
use Illuminate\Http\Request;

/** Super admin: credit settings, credits per plan, and a read-only view of wallets + ledger. */
class CreditAdminController extends Controller
{
    public function __construct(private readonly Settings $settings) {}

    public function settings()
    {
        return response()->json(['settings' => $this->settings->all(), 'defaults' => $this->settings->defaults()]);
    }

    public function updateSettings(Request $request)
    {
        $settings = $this->settings->update($request->all(), $request->user()?->id);

        return response()->json(['settings' => $settings, 'defaults' => $this->settings->defaults()]);
    }

    public function plans()
    {
        $plans = Plan::with('product:id,name,slug')
            ->orderBy('product_id')->orderBy('scope')->orderBy('price_cents')
            ->get(['id', 'product_id', 'name', 'slug', 'scope', 'price_cents', 'billing_period', 'is_active', 'included_credits', 'credits_per_seat']);

        return response()->json(['plans' => $plans]);
    }

    public function updatePlan(Request $request, Plan $plan)
    {
        $data = $request->validate([
            'included_credits' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'credits_per_seat' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
        ]);
        $plan->forceFill($data)->save();

        return response()->json(['plan' => $plan->only(['id', 'name', 'slug', 'scope', 'included_credits', 'credits_per_seat'])]);
    }

    /** Wallets, newest activity first; ?kind=org|seat|personal, ?q= name/email/slug. */
    public function wallets(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $wallets = CreditWallet::with(['org:id,name,slug', 'user:id,name,email'])
            ->when($request->query('kind'), fn ($w, $k) => $w->where('kind', $k))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.mb_strtolower($q).'%';
                $w->where(fn ($x) => $x
                    ->whereHas('org', fn ($o) => $o->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(slug) like ?', [$like]))
                    ->orWhereHas('user', fn ($u) => $u->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like])));
            })
            ->orderByDesc('updated_at')
            ->paginate(50);
        $wallets->getCollection()->transform(fn (CreditWallet $w) => $this->presentWallet($w));

        return response()->json(array_merge($wallets->toArray(), ['credit_period' => $this->settings->get('credit_period')]));
    }

    public function org(Organization $org)
    {
        $wallets = CreditWallet::with('user:id,name,email')->where('org_id', $org->id)->orderBy('kind')->get();

        return response()->json([
            'org' => $org->only(['id', 'name', 'slug']),
            'wallets' => $wallets->map(fn ($w) => $this->presentWallet($w)),
            'ledger' => $this->ledger($wallets->pluck('id')->all()),
        ]);
    }

    public function user(User $user)
    {
        $wallets = CreditWallet::with('org:id,name,slug')->where('user_id', $user->id)->orderBy('kind')->get();

        return response()->json([
            'user' => $user->only(['id', 'name', 'email']),
            'wallets' => $wallets->map(fn ($w) => $this->presentWallet($w)),
            'ledger' => $this->ledger($wallets->pluck('id')->all()),
        ]);
    }

    /** POST admin/credits/adjust {owner_type: org|user, owner_id, amount (±), reason} */
    public function adjust(Request $request, CreditService $credits)
    {
        $data = $request->validate([
            'owner_type' => ['required', 'in:org,user'],
            'owner_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'not_in:0', 'min:-100000000', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $owner = $data['owner_type'] === 'org' ? Organization::findOrFail($data['owner_id']) : User::findOrFail($data['owner_id']);
        $credits->adjust($owner, (float) $data['amount'], $data['reason'], $request->user());

        return $data['owner_type'] === 'org' ? $this->org($owner) : $this->user($owner);
    }

    private function ledger(array $walletIds)
    {
        $users = [];
        $entries = CreditLedgerEntry::whereIn('wallet_id', $walletIds)->orderByDesc('id')->limit(200)->get();
        $products = Product::whereIn('id', $entries->pluck('product_id')->filter()->unique())->get(['id', 'name', 'slug'])->keyBy('id');
        $meters = (array) $this->settings->get('meters');

        return $entries->map(function (CreditLedgerEntry $e) use (&$users, $products, $meters) {
            if ($e->user_id && ! array_key_exists($e->user_id, $users)) {
                $users[$e->user_id] = User::find($e->user_id)?->only(['id', 'name', 'email']);
            }
            $meter = $e->meta['meter'] ?? null;

            return $e->toArray() + [
                'user' => $e->user_id ? $users[$e->user_id] : null,
                // Which product used the credits, and the meter's label (owner 2026-12-04: Studio + Intel lines).
                'product' => $e->product_id ? $products->get($e->product_id)?->only(['id', 'name', 'slug']) : null,
                'meter_label' => is_string($meter) ? ($meters[$meter]['label'] ?? $meter) : null,
            ];
        });
    }

    private function presentWallet(CreditWallet $w): array
    {
        return [
            'id' => $w->id, 'kind' => $w->kind, 'period' => $w->period,
            'included_balance' => $w->included_balance, 'purchased_balance' => $w->purchased_balance,
            'balance' => $w->total(), 'updated_at' => $w->updated_at?->toJSON(),
            'org' => $w->relationLoaded('org') && $w->org ? $w->org->only(['id', 'name', 'slug']) : null,
            'user' => $w->relationLoaded('user') && $w->user ? $w->user->only(['id', 'name', 'email']) : null,
        ];
    }
}
