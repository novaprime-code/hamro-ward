<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Models;

use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Moderation\Enums\VelocityAlertState;
use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One statement that a ward's report rate jumped (`HW-E14-F05-T01`).
 *
 * It names no reporter and no report, on purpose. The alert is about a window
 * of time; the reports are in the queue to be read on their own merits, and
 * keeping identities out of this row means it can outlive the reporter links
 * of the reports that caused it (docs/12 §15).
 *
 * @property string $id
 * @property string $ward_id
 * @property int $reports
 * @property int $distinct_reporters
 * @property VelocityAlertState $state
 */
final class ReportVelocityAlert extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    protected $table = 'report_velocity_alerts';

    protected $guarded = [];

    protected $casts = [
        'window_started_at' => 'immutable_datetime',
        'window_ended_at' => 'immutable_datetime',
        'answered_at' => 'immutable_datetime',
        'reports' => 'integer',
        'distinct_reporters' => 'integer',
        'baseline_per_hour' => 'float',
        'multiple' => 'float',
        'state' => VelocityAlertState::class,
    ];

    /** @return BelongsTo<TenantAdminUnit, $this> */
    public function ward(): BelongsTo
    {
        return $this->belongsTo(TenantAdminUnit::class, 'ward_id');
    }

    public function isOpen(): bool
    {
        return $this->state === VelocityAlertState::Open;
    }
}
