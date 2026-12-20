<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Credits with their own expiry: a top-up or admin grant (bucket purchased), or a monthly grant in "months" expiry mode (bucket included). */
class CreditLot extends Model
{
    protected $fillable = ['wallet_id', 'bucket', 'source', 'reference', 'credits', 'remaining', 'expires_at', 'expired_at', 'meta'];

    protected function casts(): array
    {
        return ['credits' => 'float', 'remaining' => 'float', 'expires_at' => 'datetime', 'expired_at' => 'datetime', 'meta' => 'array'];
    }
}
