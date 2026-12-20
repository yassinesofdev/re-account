<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * kind org = an org's shared pool · seat = one member's monthly allowance in an org ·
 * personal = a solo user's wallet. Balances change only through CreditService (with a ledger row).
 */
class CreditWallet extends Model
{
    use HasUuids;

    public const ORG = 'org';

    public const SEAT = 'seat';

    public const PERSONAL = 'personal';

    protected $fillable = ['kind', 'owner_key', 'org_id', 'user_id', 'included_balance', 'purchased_balance', 'period'];

    protected function casts(): array
    {
        return ['included_balance' => 'float', 'purchased_balance' => 'float'];
    }

    public function total(): float
    {
        return round($this->included_balance + $this->purchased_balance, 4);
    }

    public static function ownerKey(string $kind, ?string $orgId, ?string $userId): string
    {
        return match ($kind) {
            self::ORG => "org:{$orgId}",
            self::SEAT => "seat:{$orgId}:{$userId}",
            default => "user:{$userId}",
        };
    }

    /** @return HasMany<CreditLedgerEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class, 'wallet_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Organization, $this> */
    public function org(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }
}
