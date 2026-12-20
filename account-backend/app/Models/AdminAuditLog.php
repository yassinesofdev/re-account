<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One audited write (App\Services\AdminAudit): super-admin (source admin) or a customer's org change (source customer). Append-only: updates and deletes throw. */
class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'actor_id', 'actor_email', 'action', 'target_type', 'target_id',
        'before', 'after', 'reason', 'ip_address', 'user_agent', 'created_at', 'source',
    ];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit log entries are append-only.'));
    }
}
