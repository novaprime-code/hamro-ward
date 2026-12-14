<?php

declare(strict_types=1);

namespace App\Modules\Staff\Http\Middleware;

use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Enums\TenantStatus;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantSchema;
use App\Modules\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Points the tenant connections at the municipality a STAFF url names, and
 * refuses the request if this member of staff has no business there
 * (`HW-E14-F01-T03`, docs/12 §11.5).
 *
 * Three things differ from the public `ResolveTenant`, each for a reason:
 *
 *  1. **The municipality is named by its tenant key, not by a slug path.**
 *     Staff work on a municipality before it is published and while it is
 *     being checked, so an address that depends on publication would hide
 *     exactly the municipalities that need the most work. It is also the
 *     convention the settings endpoints already use.
 *  2. **An unpublished or not-yet-active municipality is reachable.** A queue
 *     has to be workable before launch; `provisioning` and `maintenance` are
 *     states a moderator may still read, so tenancy is initialized with
 *     `allowInactive`.
 *  3. **Membership is checked here**, by the policy, so that no controller
 *     can forget it. A member of staff of one municipality probing another's
 *     queue gets a 404 and learns nothing; a member in the wrong role gets a
 *     403, because they already know the place exists and the honest answer
 *     is "not with this role".
 *
 * A municipality whose schema is behind this deployment's is still a 503,
 * exactly as on the public path: serving new code against old columns is
 * worse for staff than for the public, because staff WRITE.
 */
final class ResolveStaffTenant
{
    public function __construct(private readonly TenantManager $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $staff = $request->user();

        // Belt and braces: the route group already authenticates on the staff
        // guard, so this can only be a misrouted request.
        abort_unless($staff instanceof StaffUser, 404);

        $tenant = $this->tenantFrom($request);

        /*
         * `view` is the floor — any live role, or operator_admin. A narrower
         * right (moderate, manage) is the controller's to ask for, because it
         * differs per endpoint: reading a queue and deciding an item are not
         * the same authority.
         */
        Gate::forUser($staff)->authorize('view', $tenant);

        if ($tenant->status === TenantStatus::Archived || $tenant->status === TenantStatus::Suspended) {
            throw new ServiceUnavailableHttpException(
                300,
                'This municipality is not open for staff work at the moment.',
            );
        }

        if ($tenant->schema_version !== self::expectedSchema()) {
            throw new ServiceUnavailableHttpException(
                300,
                'This municipality is being updated. Its queue will be back shortly.',
            );
        }

        $this->tenancy->initialize($tenant, allowInactive: true);

        $request->attributes->set('tenant', $tenant);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tenancy->end();
    }

    /**
     * The municipality named by `{tenant_key}`, or a 404 — which is also the
     * answer for a key that exists but whose database has never been created,
     * because there is nothing there to read.
     */
    private function tenantFrom(Request $request): Tenant
    {
        $key = (string) $request->route('tenant_key');

        $tenant = Tenant::query()->where('tenant_key', $key)->first();

        if ($tenant === null) {
            throw new NotFoundHttpException('No such municipality.');
        }

        return $tenant;
    }

    /** The newest tenant migration this deployment ships; read once. */
    private static function expectedSchema(): ?string
    {
        static $expected = false;

        if ($expected === false) {
            $expected = TenantSchema::expectedVersion();
        }

        return $expected;
    }
}
