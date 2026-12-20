<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A sign-in (`sid`), shared by the RE-Account session and the product sessions handed off from it. */
class LoginSession extends Model
{
    use HasUuids;

    public const REPLACED = 'replaced';

    public const LOGOUT = 'logout';

    public const PASSWORD_RESET = 'password_reset';

    public const PASSWORD_CHANGED = 'password_changed';

    public const ADMIN = 'admin';

    /** The user was suspended, or (status only, never stored) their org context is suspended. */
    public const SUSPENDED = 'suspended';

    public const ADMIN_SIGN_OUT = 'admin_sign_out';

    protected $fillable = ['user_id', 'ip_address', 'user_agent', 'last_seen_at', 'revoked_at', 'revoked_reason'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }
}
