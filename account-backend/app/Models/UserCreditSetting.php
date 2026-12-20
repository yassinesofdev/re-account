<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A solo user's own credit settings: alert thresholds (null = platform default). */
class UserCreditSetting extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'alert_thresholds'];

    protected function casts(): array
    {
        return ['alert_thresholds' => 'array'];
    }
}
