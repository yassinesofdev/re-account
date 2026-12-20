<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Admin → Audit (.project/plans/admin-accounts.md).
 *   GET admin/audit?source=&target_type=&target_id=&actor_id=&action=&from=&to=&per_page=&page=
 *     source: admin (super-admin writes) | customer (org owners/admins changing their own org).
 *     Newest first; Laravel paginator JSON (data, current_page, last_page, per_page, total).
 *     `action` matches exactly, or as a prefix when it ends with "." (e.g. `user.`).
 *     from/to: dates or datetimes (a bare `to` date = end of that day). `actor` = alias of actor_id.
 *     Rows: {id, action, actor: {id, name, email}|null, target_type, target_id, target_label,
 *            before, after, reason, ip, user_agent, created_at}
 *   GET admin/audit/actions → {actions: [string]} (distinct actions recorded, for the filter)
 */
class AuditAdminController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'source' => ['nullable', 'in:admin,customer'],
            'target_type' => ['nullable', 'string', 'max:32'],
            'target_id' => ['nullable', 'string', 'max:64'],
            'actor_id' => ['nullable', 'uuid'],
            'actor' => ['nullable', 'uuid'],
            'action' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $actor = $data['actor_id'] ?? $data['actor'] ?? null;

        $page = AdminAuditLog::query()
            ->when($data['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($data['target_type'] ?? null, fn ($q, $v) => $q->where('target_type', $v))
            ->when($data['target_id'] ?? null, fn ($q, $v) => $q->where('target_id', $v))
            ->when($actor, fn ($q, $v) => $q->where('actor_id', $v))
            ->when($data['action'] ?? null, fn ($q, $v) => str_ends_with($v, '.')
                ? $q->where('action', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $v).'%')
                : $q->where('action', $v))
            ->when($data['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)))
            ->when($data['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)
                ? Carbon::parse($v)->endOfDay()
                : Carbon::parse($v)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($data['per_page'] ?? 50);

        $rows = self::presentMany($page->getCollection());

        return response()->json($page->setCollection($rows));
    }

    public function actions()
    {
        return response()->json(['actions' => AdminAuditLog::query()->distinct()->orderBy('action')->pluck('action')]);
    }

    /** The latest entries about one target (detail pages). */
    public static function latestFor(string $type, string $id, int $limit = 20): Collection
    {
        return self::presentMany(AdminAuditLog::query()->where('target_type', $type)->where('target_id', $id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get());
    }

    /** @param  Collection<int, AdminAuditLog>  $entries */
    public static function presentMany(Collection $entries): Collection
    {
        $userIds = $entries->pluck('actor_id')
            ->merge($entries->where('target_type', 'user')->pluck('target_id'))
            ->filter()->unique()->values();
        $users = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');
        $orgs = Organization::query()->whereIn('id', $entries->where('target_type', 'organization')->pluck('target_id')->filter()->unique())
            ->get(['id', 'name'])->keyBy('id');

        return $entries->map(function (AdminAuditLog $e) use ($users, $orgs) {
            $actor = $e->actor_id ? $users->get($e->actor_id) : null;

            return [
                'id' => $e->id,
                'source' => $e->source ?? 'admin',
                'action' => $e->action,
                'actor' => $e->actor_id ? ['id' => $e->actor_id, 'name' => $actor?->name, 'email' => $actor?->email ?? $e->actor_email] : null,
                'target_type' => $e->target_type,
                'target_id' => $e->target_id,
                'target_label' => match ($e->target_type) {
                    'user' => $users->get($e->target_id)?->email,
                    'organization' => $orgs->get($e->target_id)?->name,
                    default => null,
                },
                'before' => $e->before,
                'after' => $e->after,
                'reason' => $e->reason,
                'ip' => $e->ip_address,
                'user_agent' => $e->user_agent,
                'created_at' => $e->created_at?->toJSON(),
            ];
        })->values();
    }
}
