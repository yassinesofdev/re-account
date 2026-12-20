<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Models\User;
use App\Services\AdminAudit;
use App\Services\Settings;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every successful super-admin write (POST/PUT/PATCH/DELETE under api/admin) in the audit
 * log (.project/plans/admin-accounts.md), so no admin write can be missed:
 *   - action: ACTIONS["METHOD uri"], else `admin.<method> <uri>` (still recorded);
 *   - target: the route's bound model (user, organization, plan, product, coupon), the credits
 *     owner for credits/adjust, or the settings group;
 *   - before/after: the changed attributes of the target (settings: the keys sent), plus the
 *     request input under after.request. Secrets are dropped by AdminAudit.
 * Controllers that record their own richer entry set the request attribute `audited` = true.
 * Failed requests (4xx/5xx) are not recorded.
 */
class AuditAdminWrites
{
    public const ACTIONS = [
        'PUT api/admin/users/{user}/password' => 'user.password_set',
        'PUT api/admin/users/{user}/label' => 'user.label',
        'PUT api/admin/orgs/{org}/label' => 'organization.label',
        'POST api/admin/users/{user}/coupon' => 'coupon.apply',
        'POST api/admin/orgs/{org}/coupon' => 'coupon.apply',
        'POST api/admin/coupons' => 'coupon.create',
        'PUT api/admin/coupons/{coupon}' => 'coupon.update',
        'DELETE api/admin/coupons/{coupon}' => 'coupon.delete',
        'POST api/admin/coupons/{coupon}/stripe-sync' => 'coupon.sync',
        'POST api/admin/products' => 'product.create',
        'PUT api/admin/products/{product}' => 'product.update',
        'DELETE api/admin/products/{product}' => 'product.delete',
        'POST api/admin/products/{product}/stripe-sync' => 'product.sync',
        'POST api/admin/plans' => 'plan.create',
        'PUT api/admin/plans/{plan}' => 'plan.update',
        'DELETE api/admin/plans/{plan}' => 'plan.delete',
        'POST api/admin/plans/{plan}/stripe-sync' => 'plan.sync',
        'PUT api/admin/billing/tax' => 'settings.tax',
        'PUT api/admin/security' => 'settings.security',
        'PUT api/admin/credits/settings' => 'credits.settings',
        'PUT api/admin/credits/plans/{plan}' => 'credits.plan',
        'POST api/admin/credits/adjust' => 'credits.adjust',
    ];

    /** Settings-group targets (id) for writes without a bound model. */
    private const SETTINGS = [
        'settings.tax' => 'tax',
        'settings.security' => 'security',
        'credits.settings' => 'credits',
    ];

    private const IGNORED_ATTRIBUTES = ['updated_at'];

    public function __construct(private readonly AdminAudit $audit, private readonly Settings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $route = $request->route();
        $key = $request->method().' '.($route?->uri() ?? $request->path());
        $action = self::ACTIONS[$key] ?? 'admin.'.strtolower($key);

        $target = $this->target($request, $action);
        $before = $target instanceof Model ? $target->getAttributes() : null;
        $settingsKeys = isset(self::SETTINGS[$action]) ? array_keys($request->all()) : [];
        $settingsBefore = $settingsKeys ? array_intersect_key($this->settings->all(), array_flip($settingsKeys)) : null;

        $response = $next($request);

        if ($response->getStatusCode() >= 400 || $request->attributes->get('audited') === true) {
            return $response;
        }

        $input = $request->except(['reason']);
        if (isset(self::SETTINGS[$action])) {
            $this->settings->forget(); // the controller saved through its own instance
            $after = array_intersect_key($this->settings->all(), array_flip($settingsKeys));
            $this->audit->record($action, ['type' => 'settings', 'id' => self::SETTINGS[$action]], $settingsBefore, $after, $request->input('reason'));

            return $response;
        }

        if ($target instanceof Model) {
            $fresh = $target->newQuery()->whereKey($target->getKey())->first();
            [$old, $new] = self::diff($before ?? [], $fresh?->getAttributes() ?? []);
            $this->audit->record($action, $target, $fresh ? $old : $before, $new + ['request' => $input], $request->input('reason'));

            return $response;
        }

        // A create: the new row's id from the JSON response when there is one.
        $created = $this->createdFrom($response);
        $this->audit->record($action, $created, null, ['request' => $input], $request->input('reason'));

        return $response;
    }

    private function target(Request $request, string $action): Model|array|null
    {
        foreach ($request->route()?->parameters() ?? [] as $param) {
            if ($param instanceof Model) {
                return $param;
            }
        }
        if ($action === 'credits.adjust') {
            $id = (string) $request->input('owner_id');

            return $request->input('owner_type') === 'org' ? Organization::find($id) : User::find($id);
        }

        return null;
    }

    /** ['type' => 'coupon', 'id' => …] from a `{coupon: {...}}`-style 201 response, else null. */
    private function createdFrom(Response $response): ?array
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 201) {
            return null;
        }
        foreach ((array) $response->getData(true) as $type => $row) {
            if (is_array($row) && isset($row['id'])) {
                return ['type' => (string) $type, 'id' => $row['id']];
            }
        }

        return null;
    }

    /** @return array{0: array, 1: array} the changed attributes, old and new */
    public static function diff(array $before, array $after): array
    {
        $old = $new = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $k) {
            if (in_array($k, self::IGNORED_ATTRIBUTES, true)) {
                continue;
            }
            $a = $before[$k] ?? null;
            $b = $after[$k] ?? null;
            if ($a != $b) {
                $old[$k] = $a;
                $new[$k] = $b;
            }
        }

        return [$old, $new];
    }
}
