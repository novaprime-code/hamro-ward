<?php

declare(strict_types=1);

namespace App\Modules\Staff\Http\Controllers;

use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\ChangeSetting;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Settings\SettingKey;
use App\Modules\Tenancy\Settings\Settings;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/v1/staff/settings
 * PUT /api/v1/staff/settings/{key}
 * GET /api/v1/staff/tenants/{tenant_key}/settings
 * PUT /api/v1/staff/tenants/{tenant_key}/settings/{key}
 *
 * The controls behind the submission kill switch (`HW-E11-F01-T04`,
 * FR-ISS-10, docs/12 §12.4). Admin host only, operator_admin only, every
 * change audited in the database it applies to.
 *
 * A REASON IS REQUIRED, by the endpoint and by the central column. These are
 * the settings that turn a public feature off for a whole municipality or for
 * the country, and the question asked afterwards is never "what was it set
 * to" — the row says that — but "why". A note is the cheapest possible way to
 * have that answer, and it has to be taken at the moment of the change
 * because nobody reconstructs it later.
 *
 * An unknown key is a 404: SettingKey is an allowlist, and a typo must not
 * create a setting that reads plausibly and controls nothing.
 */
final class SettingsController
{
    /**
     * Every setting and its platform value, so the settings screen can draw
     * the controls without knowing the allowlist.
     *
     * operator_admin only, like the write: these are the values that apply
     * everywhere nobody has overridden them, and the screen that shows them
     * is the one that changes them.
     */
    public function indexPlatform(Request $request, Settings $settings): JsonResponse
    {
        $this->operatorAdmin($request);

        return response()->json([
            'data' => array_map(
                fn (SettingKey $key): array => [
                    'key' => $key->value,
                    'value' => $key->toStorage($settings->platform($key)),
                    'tenant_overridable' => $key->isTenantOverridable(),
                ],
                SettingKey::cases(),
            ),
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * One municipality's settings: the platform default, this
     * municipality's override if it has one, and the value actually in force.
     *
     * All three, because "paused" on its own does not tell an operator
     * whether this municipality chose it or inherited it, and the
     * confirmation dialog §12.4 asks for has to be able to say which it is
     * about to change. `effective` is computed by the same code the
     * submission path reads, not re-derived here: a screen that worked out
     * the override rule for itself is a second implementation of it.
     *
     * Readable by any role with a live membership — a moderator seeing that
     * reporting is paused in their municipality is context, not privilege —
     * while changing one stays operator_admin's.
     */
    public function indexTenant(
        Request $request,
        string $tenantKey,
        Settings $settings,
        TenantManager $tenancy,
    ): JsonResponse {
        $staff = $this->staff($request);
        $tenant = $this->municipality($tenantKey);

        /*
         * The same policy ResolveStaffTenant applies, called by hand because
         * these routes take a tenant key rather than a public path and so do
         * not go through that middleware. `view` is any role: a moderator
         * who cannot see that reporting is paused here cannot explain their
         * own empty queue. No membership is a 404, not a 403 — a stranger
         * must not learn the municipality is on the platform.
         */
        Gate::forUser($staff)->authorize('view', $tenant);

        /*
         * One tenant connection for every key, rather than one per key: the
         * overrides are a handful of rows in a table with a primary key, and
         * opening the municipality three times to read three of them would
         * be three connections for no reason.
         */
        $rows = $tenancy->run($tenant, fn (): array => array_map(
            function (SettingKey $key) use ($settings): array {
                $override = $key->isTenantOverridable() ? $settings->tenantOverride($key) : null;

                return [
                    'key' => $key->value,
                    'platform' => $key->toStorage($settings->platform($key)),
                    'override' => $override === null ? null : $key->toStorage($override),
                    'effective' => $key->toStorage(
                        $key === SettingKey::IssuesSubmissionsPaused
                            ? $settings->paused($key)
                            : $settings->value($key),
                    ),
                    'tenant_overridable' => $key->isTenantOverridable(),
                ];
            },
            SettingKey::cases(),
        ), allowInactive: true);

        return response()->json([
            'data' => $rows,
            'meta' => ['tenant_key' => $tenant->tenant_key],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function platform(Request $request, string $key, ChangeSetting $change, Settings $settings): JsonResponse
    {
        $staff = $this->operatorAdmin($request);
        $setting = $this->key($key);
        $validated = $this->validated($request, $setting);

        $change->platform($setting, $setting->toStorage($validated['value']), $validated['reason'], $staff->id);

        return response()->json([
            'data' => [
                'key' => $setting->value,
                'scope' => 'platform',
                'value' => $setting->toStorage($settings->platform($setting)),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function tenant(
        Request $request,
        string $tenantKey,
        string $key,
        ChangeSetting $change,
        Settings $settings,
    ): JsonResponse {
        $staff = $this->operatorAdmin($request);
        $setting = $this->key($key);

        if (! $setting->isTenantOverridable()) {
            throw new NotFoundHttpException("{$setting->value} cannot be set for one municipality.");
        }

        $tenant = $this->municipality($tenantKey);

        $validated = $this->validated($request, $setting);

        $change->tenant($tenant, $setting, $setting->toStorage($validated['value']), $validated['reason'], $staff->id);

        return response()->json([
            'data' => [
                'key' => $setting->value,
                'scope' => 'tenant',
                'tenant_key' => $tenant->tenant_key,
                'value' => $setting->toStorage($validated['value']),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Only operator_admin, whatever memberships the account holds
     * (StaffTenantPolicy::manage says the same for a tenant's settings; this
     * is the platform-wide half, which has no tenant to check against).
     *
     * 403 rather than 404: a member of staff signed in on the admin host
     * already knows this endpoint exists, and the honest answer is "not with
     * your role".
     */
    private function operatorAdmin(Request $request): StaffUser
    {
        $staff = $this->staff($request);

        abort_unless($staff->isOperatorAdmin(), 403, 'Only an operator admin may change settings.');

        return $staff;
    }

    private function staff(Request $request): StaffUser
    {
        $staff = $request->user();

        abort_unless($staff instanceof StaffUser, 404);

        return $staff;
    }

    private function municipality(string $tenantKey): Tenant
    {
        $tenant = Tenant::query()->where('tenant_key', $tenantKey)->first();

        if ($tenant === null) {
            throw new NotFoundHttpException('No such municipality.');
        }

        return $tenant;
    }

    private function key(string $key): SettingKey
    {
        $setting = SettingKey::tryFrom($key);

        if ($setting === null) {
            throw new NotFoundHttpException("No setting named {$key}.");
        }

        return $setting;
    }

    /**
     * @return array{value: mixed, reason: string}
     */
    private function validated(Request $request, SettingKey $setting): array
    {
        $validated = $request->validate([
            'value' => $setting->rules(),
            // Long enough to be a sentence, because "test" is not a reason.
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        if (! $request->boolean('confirm')) {
            /*
             * The confirmation the dialog in §12.4 asks for, enforced here as
             * well as drawn there. A client that posts without it has skipped
             * the screen that states the effect, and a kill switch thrown by
             * a stray script is a worse outcome than an extra field.
             */
            throw ValidationException::withMessages([
                'confirm' => 'Confirm that you have read what this change does.',
            ]);
        }

        return ['value' => $validated['value'], 'reason' => $validated['reason']];
    }
}
