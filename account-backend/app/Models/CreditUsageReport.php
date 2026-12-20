<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A product's usage report (unique per product + idempotency key). */
class CreditUsageReport extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['product_id', 'idempotency_key', 'user_id', 'org_id', 'meter', 'usage', 'credits', 'occurred_at'];

    protected function casts(): array
    {
        return ['usage' => 'array', 'credits' => 'float', 'occurred_at' => 'datetime'];
    }
}
