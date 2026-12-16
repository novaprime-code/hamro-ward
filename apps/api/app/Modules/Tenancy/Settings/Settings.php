<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Settings;

use App\Modules\Tenancy\Models\PlatformSetting;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\TenantManager;

/**
 * Reads a setting as the pair it is: the platform default in central, the
 * municipality's override in its own database (docs/12 §12.4).
 *
 * NOT CACHED, deliberately. The kill switch has an acceptance criterion —
 * submissions blocked within one minute of the toggle (`HW-E11-F01-T04`) — and
 * the only cache that honours that is one with a sub-minute lifetime, which on
 * a submission endpoint saves one indexed primary-key lookup per report. A
 * cache here would be a second place for the switch to be wrong, in exchange
 * for nothing. Add one when something hot enough to need it reads a setting.
 *
 * `value()` resolves the override; `paused()` is the kill switch, which does
 * NOT resolve it — see below.
 *
 * Every read goes through SettingKey::cast, so a caller gets the type the
 * setting is defined to hold — a bool, an int, a ReportingScope — and never
 * the raw jsonb. The typed faces onto this live in each module (IssueSettings),
 * which is where `mixed` stops.
 */
final class Settings
{
    public function __construct(private readonly TenantManager $tenancy) {}

    /**
     * Platform value only: the default a municipality overrides.
     */
    public function platform(SettingKey $key): mixed
    {
        $row = PlatformSetting::query()->whereKey($key->value)->first();

        return $row === null ? $key->default() : $key->cast($row->value);
    }

    /**
     * The override set by the municipality whose database is open, or null
     * when it has set none — or when no tenant is open at all, which is the
     * normal state on a central request.
     */
    public function tenantOverride(SettingKey $key): mixed
    {
        if (! $key->isTenantOverridable() || ! $this->tenancy->initialized()) {
            return null;
        }

        $row = TenantSetting::query()->whereKey($key->value)->first();

        return $row === null ? null : $key->cast($row->value);
    }

    /**
     * The effective value of a setting: the open municipality's override if
     * it has one, otherwise the platform default (§12.4).
     */
    public function value(SettingKey $key): mixed
    {
        return $this->tenantOverride($key) ?? $this->platform($key);
    }

    /**
     * Whether a kill switch is on anywhere that covers the open municipality.
     *
     * This is OR, not override, and the difference matters. §12.4's rule —
     * tenant value wins — is right for a setting that describes how a
     * municipality works, such as the reporting scope. A kill switch is not
     * that: it is the operator stopping something, and a stored tenant `false`
     * that outranked a platform `true` would mean the platform-wide pause
     * silently skipped every municipality that had ever paused and resumed.
     * Pausing the platform pauses everywhere; pausing one municipality leaves
     * the others alone (both asserted in SubmissionKillSwitchTest).
     */
    public function paused(SettingKey $key): bool
    {
        return $this->platform($key) === true || $this->tenantOverride($key) === true;
    }
}
