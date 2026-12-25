<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Console;

use App\Modules\Moderation\Actions\DetectReportVelocity;
use App\Modules\Tenancy\Enums\TenantStatus;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * `hw:moderation:velocity` — the brigading watch (`HW-E14-F05-T01`;
 * FR-MOD-06, docs/12 §16).
 *
 * Looping over every municipality is allowed here and forbidden in a request
 * handler (docs/12 §4.4): this is a console command, which is exactly the
 * place that rule carves out for work like this.
 *
 * A failure in one municipality is reported and the rest are still visited.
 * The work is idempotent — the same window judged twice raises one alert,
 * because an open alert suppresses the next — so the following run picks up
 * whatever a broken database missed.
 */
final class DetectReportVelocityCommand extends Command
{
    protected $signature = 'hw:moderation:velocity';

    protected $description = 'Alert moderators when one ward\'s report rate jumps (docs/12 §16)';

    public function handle(DetectReportVelocity $detect, TenantManager $tenancy): int
    {
        $tenants = Tenant::query()
            ->whereIn('status', [TenantStatus::Active->value, TenantStatus::Maintenance->value])
            ->orderBy('id')
            ->get();

        $raised = 0;
        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $alerts = $tenancy->run($tenant, fn (): array => $detect->handle(), allowInactive: true);

                foreach ($alerts as $alert) {
                    $raised++;

                    $this->warn(sprintf(
                        '%s ward %s: %d reports from %d senders in the last window, %.1f× its own average.',
                        $tenant->tenant_key,
                        (string) ($alert->ward?->getAttribute('ward_number') ?? '?'),
                        $alert->reports,
                        $alert->distinct_reporters,
                        $alert->multiple,
                    ));
                }
            } catch (Throwable $failure) {
                $failed++;

                $this->warn(sprintf(
                    'Could not read report velocity in %s: %s',
                    $tenant->tenant_key,
                    $failure->getMessage(),
                ));
            }
        }

        $read = $tenants->count() - $failed;

        $this->info(sprintf(
            'Raised %d alert(s) across %d municipalit%s%s.',
            $raised,
            $read,
            $read === 1 ? 'y' : 'ies',
            $failed > 0 ? sprintf(' (%d could not be read)', $failed) : '',
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
