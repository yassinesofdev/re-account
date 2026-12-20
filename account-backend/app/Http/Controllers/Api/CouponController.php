<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Plan;
use App\Services\Billing\Vat;
use App\Services\Coupons\CouponService;
use App\Services\Credits\CreditTopUps;
use Illuminate\Http\Request;

/**
 * POST coupons/check {code, plan_id, quantity?} or {code, pack, org?}: is the code valid here,
 * and what does the first payment cost with it (discount first, then VAT)?
 */
class CouponController extends Controller
{
    public function check(Request $request, CouponService $coupons, Vat $vat, CreditTopUps $topUps)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'plan_id' => ['required_without:pack', 'nullable', 'uuid'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'pack' => ['required_without:plan_id', 'nullable', 'integer', 'min:0'],
            'org' => ['nullable', 'string'],
        ]);

        if (! empty($data['plan_id'])) {
            $plan = Plan::where('id', $data['plan_id'])->where('is_active', true)->firstOrFail();
            $coupon = $coupons->forPlan($data['code'], $plan);
            $before = $plan->totalFor((int) ($data['quantity'] ?? ($plan->isPerSeat() ? $plan->minSeats() : 1)));
        } else {
            $owner = $request->user();
            if (! empty($data['org'])) {
                $owner = Organization::where('slug', $data['org'])->firstOrFail();
                abort_unless($request->user()->can('update', $owner), 403);
            }
            $pack = collect($topUps->packs()['packs'])->firstWhere('index', (int) $data['pack']);
            abort_unless($pack, 404, 'That credit pack is not available.');
            $coupon = $coupons->forCredits($data['code'], (int) $pack['credits'], $owner);
            $before = (int) $pack['amount_minor'];
        }

        $discount = $coupon->discountOn($before);

        return response()->json(['coupon' => [
            ...$coupons->present($coupon, $before),
            'before_cents' => $before,
            'after_cents' => $before - $discount,
            ...['tax' => $vat->on($before - $discount)],
        ]]);
    }
}
