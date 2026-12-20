<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A member's monthly org-pool limit: null = unlimited, 0 = no pool access. */
class CreditMemberLimit extends Model
{
    protected $fillable = ['org_id', 'user_id', 'monthly_limit', 'updated_by'];

    protected function casts(): array
    {
        return ['monthly_limit' => 'float'];
    }
}
