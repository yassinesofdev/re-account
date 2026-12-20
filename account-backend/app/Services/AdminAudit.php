<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * The admin audit log (.project/plans/admin-accounts.md). Every super-admin write calls record():
 *
 *   app(AdminAudit::class)->record('user.suspend', $user, before: [...], after: [...], reason: $reason);
 *
 * - $target: a model (type from TARGET_TYPES, else its snake_case class name; id = its key), or
 *   ['type' => 'settings', 'id' => 'security'], or null.
 * - before/after: plain arrays of what changed. Secrets are dropped (keys containing password,
 *   secret, token, api_key, remember) wherever they appear, so passing $model->toArray() is safe.
 * - Actor, IP and user agent come from the current request (null in console/jobs).
 */
class AdminAudit
{
    /** Short, stable target types used in the log and the `admin/audit?target_type=` filter. */
    public const TARGET_TYPES = [
        User::class => 'user',
        Organization::class => 'organization',
    ];

    private const SECRET_KEY = '/password|secret|token|api_key|remember/i';

    public function __construct(private readonly Request $request) {}

    /**
     * @param  Model|array{type: string, id?: string|int|null}|null  $target
     */
    public function record(
        string $action,
        Model|array|null $target = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        string $source = 'admin',
    ): AdminAuditLog {
        [$type, $id] = self::target($target);
        $actor = $this->request->user() ?? Auth::user();

        return AdminAuditLog::create([
            'actor_id' => $actor?->getKey(),
            'actor_email' => $actor?->email,
            'action' => $action,
            'target_type' => $type,
            'target_id' => $id === null ? null : (string) $id,
            'before' => $before === null ? null : self::redact($before),
            'after' => $after === null ? null : self::redact($after),
            'reason' => $reason === null || trim($reason) === '' ? null : Str::limit(trim($reason), 500, ''),
            'ip_address' => $this->request->ip(),
            'user_agent' => Str::limit((string) $this->request->userAgent(), 250, '') ?: null,
            'source' => $source,
        ]);
    }

    /**
     * A customer's change inside their own org (owner/admin actions; owner 2026-12-03): action
     * `org.*`, target = the org, source `customer`. Never fails the change it records.
     */
    public function org(string $action, Organization $org, ?array $before = null, ?array $after = null): void
    {
        try {
            $this->record($action, $org, $before, $after, null, 'customer');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return array{0: string|null, 1: string|int|null} */
    public static function target(Model|array|null $target): array
    {
        if ($target instanceof Model) {
            return [self::TARGET_TYPES[$target::class] ?? Str::snake(class_basename($target)), $target->getKey()];
        }
        if (is_array($target)) {
            return [$target['type'] ?? null, $target['id'] ?? null];
        }

        return [null, null];
    }

    /** Drops secret-looking keys at any depth. */
    public static function redact(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET_KEY, $k)) {
                continue;
            }
            $out[$k] = is_array($v) ? self::redact($v) : $v;
        }

        return $out;
    }
}
