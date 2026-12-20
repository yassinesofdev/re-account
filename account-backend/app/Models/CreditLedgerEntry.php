<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One credit movement. Append-only: never updated or deleted. */
class CreditLedgerEntry extends Model
{
    protected $table = 'credit_ledger';

    public const UPDATED_AT = null;

    protected $fillable = [
        'wallet_id', 'type', 'bucket', 'amount', 'balance_after', 'period',
        'product_id', 'user_id', 'usage_report_id', 'idempotency_key', 'meta',
    ];

    protected function casts(): array
    {
        return ['amount' => 'float', 'balance_after' => 'float', 'meta' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The credit ledger is append-only.'));
        static::deleting(fn () => throw new LogicException('The credit ledger is append-only.'));
    }
}
