<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['coupon_id', 'subscribable_type', 'subscribable_id', 'subscription_id', 'stripe_subscription_id', 'source', 'reference', 'applied_by', 'discount_cents'])]
class CouponRedemption extends Model
{
    use HasUuids;

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
