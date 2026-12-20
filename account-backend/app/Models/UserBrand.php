<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A solo user's brand (Profile → My brand); empty fields fall back to the account. */
class UserBrand extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'display_name', 'phone', 'email', 'brn', 'logo_url', 'primary_color', 'secondary_color', 'font', 'tagline', 'profession', 'brn_expires_on', 'handle', 'website'];

    protected $casts = ['brn_expires_on' => 'date:Y-m-d'];
}
