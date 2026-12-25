<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Moderation\Enums\VelocityAlertState;
use App\Modules\Moderation\Models\ReportVelocityAlert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Watches each ward's report rate against its own recent normal
 * (`HW-E14-F05-T01`; FR-MOD-06, docs/12 §16).
 *
 * docs/12 §16 answers mass political brigading with "per-ward report velocity
 * alert to moderators", and until now nothing watched it: a coordinated run
 * against one ward arrived in the queue as ordinary volume. This is that
 * watch, and the v0.2 security review's last open finding (`15` `F-05`).
 *
 * **The threshold is relative, because wards are not comparable.** A ward of
 * 400 households and a ward of 9,000 do not share a number of reports that
 * means anything. So each ward is measured against its own average over the
 * preceding fortnight, and the alert records what that average was — a
 * moderator reading "eleven reports against a baseline of about one" can
 * judge the alert itself, which they cannot do with a bare "unusual".
 *
 * **Distinct senders, not reports.** Twenty reports from one person is the
 * rate limiter's business and it already has it (config/issues.php). Twenty
 * reports from twenty people against one ward is what §16 is about, and
 * counting senders is the only part of this that tells the two apart.
 *
 * **It writes no identity.** The count of distinct senders is a number; which
 * senders is not asked and not kept. An alert is a statement about a window
 * of time, and the reports themselves are in the queue to be read on their
 * own merits.
 *
 * Runs inside an already-opened municipality: the command is what loops.
 */
final class DetectReportVelocity
{
    public const AUDIT_RAISED = 'moderation.velocity_alert.raised';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    /**
     * Look at every published ward and raise what needs raising.
     *
     * @return list<ReportVelocityAlert> the alerts raised by this run
     */
    public function handle(?Carbon $now = null): array
    {
        $now = $now ?? now();

        $windowHours = max(1, (int) config('moderation.velocity.window_hours', 6));
        $baselineDays = max(1, (int) config('moderation.velocity.baseline_days', 14));
        $multiple = (float) config('moderation.velocity.multiple', 5.0);
        $floor = max(1, (int) config('moderation.velocity.floor', 6));
        $minSenders = max(1, (int) config('moderation.velocity.distinct_reporters', 4));
        $cooldownHours = max(0, (int) config('moderation.velocity.cooldown_hours', 24));

        $windowStart = $now->copy()->subHours($windowHours);
        $baselineStart = $windowStart->copy()->subDays($baselineDays);

        $raised = [];

        $wards = TenantAdminUnit::query()
            ->where('level', AdminLevel::Ward->value)
            ->orderBy('ward_number')
            ->get();

        foreach ($wards as $ward) {
            $wardId = (string) $ward->getAttribute('id');

            if ($this->recentlyAlerted($wardId, $now, $cooldownHours)) {
                continue;
            }

            [$reports, $senders] = $this->countWindow($wardId, $windowStart, $now);

            if ($reports < $floor || $senders < $minSenders) {
                continue;
            }

            /*
             * The baseline deliberately excludes the window being judged. A
             * window counted into its own average dilutes exactly the signal
             * it is being compared against, and the busier the burst the more
             * it hides itself.
             */
            [$baselineReports] = $this->countWindow($wardId, $baselineStart, $windowStart);

            $baselinePerHour = $baselineReports / ($baselineDays * 24);
            $expected = $baselinePerHour * $windowHours;

            /*
             * A ward with no history at all has an expectation of zero, and
             * every number is infinitely many times zero. The floor above is
             * what makes that safe: a brand new ward has to clear the same
             * absolute bar as a busy one before the multiple is consulted,
             * and a first week of genuine reports arriving a few at a time
             * never gets there.
             */
            if ($expected > 0.0 && $reports < $expected * $multiple) {
                continue;
            }

            $raised[] = $this->raise(
                $ward,
                $windowStart,
                $now,
                $reports,
                $senders,
                $baselinePerHour,
                $expected > 0.0 ? $reports / $expected : (float) $reports,
            );
        }

        return $raised;
    }

    /**
     * Reports and distinct senders in one ward between two times.
     *
     * A sender is an account where there is one and a client fingerprint
     * where there is not, which is the same identity the rate limits count
     * (docs/12 §12.3). Neither value leaves this method.
     *
     * @return array{0: int, 1: int}
     */
    private function countWindow(string $wardId, Carbon $from, Carbon $to): array
    {
        $row = DB::connection(config('tenancy.tenant_connection'))
            ->table('issues')
            ->where('ward_id', $wardId)
            ->where('submitted_at', '>=', $from)
            ->where('submitted_at', '<', $to)
            ->selectRaw('count(*) AS reports')
            ->selectRaw('count(DISTINCT coalesce(reporter_user_id::text, client_fingerprint)) AS senders')
            ->first();

        return [(int) ($row->reports ?? 0), (int) ($row->senders ?? 0)];
    }

    /**
     * Whether this ward has had its say recently.
     *
     * An open alert suppresses new ones outright — a moderator who has not
     * answered the first one does not need a second — and an answered one
     * suppresses them for the cooldown, so that a campaign lasting a day is
     * one alert rather than four identical ones nobody reads.
     */
    private function recentlyAlerted(string $wardId, Carbon $now, int $cooldownHours): bool
    {
        return ReportVelocityAlert::query()
            ->where('ward_id', $wardId)
            ->where(function ($query) use ($now, $cooldownHours): void {
                $query
                    ->where('state', VelocityAlertState::Open->value)
                    ->orWhere('created_at', '>=', $now->copy()->subHours($cooldownHours));
            })
            ->exists();
    }

    private function raise(
        TenantAdminUnit $ward,
        Carbon $windowStart,
        Carbon $windowEnd,
        int $reports,
        int $senders,
        float $baselinePerHour,
        float $multiple,
    ): ReportVelocityAlert {
        $alert = ReportVelocityAlert::query()->create([
            'ward_id' => $ward->getAttribute('id'),
            'window_started_at' => $windowStart,
            'window_ended_at' => $windowEnd,
            'reports' => $reports,
            'distinct_reporters' => $senders,
            'baseline_per_hour' => round($baselinePerHour, 3),
            'multiple' => round($multiple, 2),
            'state' => VelocityAlertState::Open,
        ]);

        /*
         * Audited as the system's own act, in the municipality it is about.
         * The changes carry the numbers rather than a sentence, so that a
         * later question about how often this fires can be answered from the
         * audit log without reading every alert row.
         */
        $this->audit->tenant(
            actor: ActorType::System,
            action: self::AUDIT_RAISED,
            subjectType: 'report_velocity_alert',
            subjectId: $alert->id,
            changes: [
                'ward_number' => $ward->getAttribute('ward_number'),
                'reports' => $reports,
                'distinct_reporters' => $senders,
                'baseline_per_hour' => round($baselinePerHour, 3),
                'multiple' => round($multiple, 2),
            ],
        );

        return $alert;
    }
}
