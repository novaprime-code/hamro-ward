<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Resources;

use App\Modules\Moderation\Models\ReportVelocityAlert;

/**
 * An alert, as the queue screen shows it (`HW-E14-F05-T01`).
 *
 * The numbers travel with it rather than a sentence built from them. A
 * moderator reading "11 reports from 9 senders, against a baseline of about
 * 1 an hour" can judge the alert itself; "unusual activity detected" asks
 * them to trust a threshold they cannot see. The screen writes the sentence,
 * in the words of whoever is reading it.
 *
 * No reporter, no report, no fingerprint: the row does not hold them and
 * could not leak them (see the migration).
 */
final class VelocityAlertResource
{
    /**
     * @return array<string, mixed>
     */
    public static function one(ReportVelocityAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'ward_number' => $alert->ward?->getAttribute('ward_number'),
            'reports' => $alert->reports,
            'distinct_reporters' => $alert->distinct_reporters,
            'baseline_per_hour' => $alert->baseline_per_hour,
            'multiple' => $alert->multiple,
            // Not nullsafe: both window columns are NOT NULL, and a CHECK
            // keeps them ordered, so there is no alert without a window.
            'window_started_at' => $alert->window_started_at->toIso8601String(),
            'window_ended_at' => $alert->window_ended_at->toIso8601String(),
            'state' => $alert->state->value,
            'note' => $alert->note,
            'answered_at' => $alert->answered_at?->toIso8601String(),
            'raised_at' => $alert->created_at?->toIso8601String(),
        ];
    }
}
