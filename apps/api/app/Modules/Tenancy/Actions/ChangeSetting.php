<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Tenancy\Models\PlatformSetting;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\Settings\SettingKey;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Changes a setting, in the database it applies to (docs/12 §12.4).
 *
 * Only an operator admin reaches this — the endpoints check that — and every
 * change carries a reason and is audited where it was made: a platform change
 * in central's audit trail, a municipality's override in its own, so a
 * tenant's export carries the history of its own settings.
 *
 * The write and its audit event share one transaction, as everywhere else in
 * this codebase: a setting that changed without a record of who changed it is
 * the one thing a kill switch must never produce.
 */
final class ChangeSetting
{
    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly RecordAuditEvent $audit,
    ) {}

    public const PLATFORM_CHANGED = 'setting.platform.changed';

    public const TENANT_CHANGED = 'setting.tenant.changed';

    /**
     * Sets the platform default. Applies everywhere no municipality has
     * overridden it — and, for a kill switch, everywhere full stop
     * (Settings::paused).
     */
    public function platform(SettingKey $key, mixed $value, string $reason, string $staffId): PlatformSetting
    {
        return DB::connection((string) config('tenancy.central_connection'))
            ->transaction(function () use ($key, $value, $reason, $staffId): PlatformSetting {
                $before = PlatformSetting::query()->whereKey($key->value)->first();

                $setting = PlatformSetting::query()->updateOrCreate(
                    ['key' => $key->value],
                    ['value' => $value, 'reason' => $reason, 'updated_by' => $staffId, 'updated_at' => now()],
                );

                /*
                 * No subject_type or subject_id: audit_events pairs them and
                 * subject_id is a uuid, which a setting key is not. A setting
                 * change is a run-level event, and the key is in `changes`
                 * along with the values and the reason.
                 */
                $this->audit->central(
                    actor: ActorType::Staff,
                    action: self::PLATFORM_CHANGED,
                    changes: [
                        'key' => $key->value,
                        'before' => $before === null ? null : $key->toStorage($before->value),
                        'after' => $value,
                        'reason' => $reason,
                    ],
                    actorId: $staffId,
                );

                return $setting;
            });
    }

    /**
     * Sets one municipality's override. The tenant must be the one currently
     * open: the row goes into its database, and writing it against whichever
     * connection happened to be initialized is how a pause lands on the wrong
     * municipality.
     */
    public function tenant(Tenant $tenant, SettingKey $key, mixed $value, string $reason, string $staffId): TenantSetting
    {
        if (! $key->isTenantOverridable()) {
            throw new InvalidArgumentException("{$key->value} is a platform-only setting.");
        }

        return $this->tenancy->run($tenant, fn (): TenantSetting => DB::connection((string) config('tenancy.tenant_connection'))
            ->transaction(function () use ($key, $value, $reason, $staffId): TenantSetting {
                $before = TenantSetting::query()->whereKey($key->value)->first();

                $setting = TenantSetting::query()->updateOrCreate(
                    ['key' => $key->value],
                    ['value' => $value, 'reason' => $reason, 'updated_by' => $staffId, 'updated_at' => now()],
                );

                // As above: run-level, so the key lives in `changes`.
                $this->audit->tenant(
                    actor: ActorType::Staff,
                    action: self::TENANT_CHANGED,
                    changes: [
                        'key' => $key->value,
                        'before' => $before === null ? null : $key->toStorage($before->value),
                        'after' => $value,
                        'reason' => $reason,
                    ],
                    actorId: $staffId,
                );

                return $setting;
            }), allowInactive: true);
    }
}
