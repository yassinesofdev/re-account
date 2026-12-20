<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An org's own credit settings: default member limit (null = none) and alert thresholds (null = platform default). */
class OrgCreditSetting extends Model
{
    protected $primaryKey = 'org_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['org_id', 'member_limit', 'alert_thresholds', 'updated_by'];

    protected function casts(): array
    {
        return ['member_limit' => 'float', 'alert_thresholds' => 'array'];
    }
}
