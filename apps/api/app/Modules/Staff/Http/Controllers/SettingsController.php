<?php

declare(strict_types=1);

namespace App\Modules\Staff\Http\Controllers;

use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\ChangeSetting;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Settings\SettingKey;
use App\Modules\Tenancy\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PUT /api/v1/staff/settings/{key}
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
    public function platform(Request $request, string $key, ChangeSetting $change, Settings $settings): JsonResponse
    {
        $staff = $this->operatorAdmin($request);
        $setting = $this->key($key);
        $validated = $this->validated($request, $setting);

        $change->platform($setting, $setting->cast($validated['value']), $validated['reason'], $staff->id);

        return response()->json([
            'data' => [
                'key' => $setting->value,
                'scope' => 'platform',
                'value' => $settings->platform($setting),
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

        $tenant = Tenant::query()->where('tenant_key', $tenantKey)->first();

        if ($tenant === null) {
            throw new NotFoundHttpException('No such municipality.');
        }

        $validated = $this->validated($request, $setting);

        $change->tenant($tenant, $setting, $setting->cast($validated['value']), $validated['reason'], $staff->id);

        return response()->json([
            'data' => [
                'key' => $setting->value,
                'scope' => 'tenant',
                'tenant_key' => $tenant->tenant_key,
                'value' => $setting->cast($validated['value']),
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
        $staff = $request->user();

        abort_unless($staff instanceof StaffUser, 404);
        abort_unless($staff->isOperatorAdmin(), 403, 'Only an operator admin may change settings.');

        return $staff;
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
