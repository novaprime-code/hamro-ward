<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Actions\PurgeReporterLinks;
use App\Modules\Tenancy\Enums\TenantStatus;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * `hw:accounts:purge-reporter-links` — the other half of docs/12 §15's
 * retention sentence: "the link is removed 90 days after resolution or on
 * account deletion".
 *
 * Account deletion is `hw:accounts:purge` and the drain behind it. This is the
 * 90 days, which until now were documented and not enforced:
 * `issues.reporter_link_purge_after` has existed since the table was created
 * with nothing writing it and nothing reading it.
 *
 * Its own command rather than a second job inside the account purge, because
 * the two answer different questions. The account purge is about one person
 * who asked to leave and runs until their ledger is clear; this is a sweep
 * over every municipality that runs for ever, on reports whose reporters have
 * asked for nothing at all.
 *
 * A failure in one municipality is reported and the rest are still visited: a
 * retention deadline is not something one unreachable database should make
 * every other municipality miss. The work is idempotent, so tomorrow's run
 * picks up whatever was skipped.
 */
final class PurgeReporterLinksCommand extends Command
{
    protected $signature = 'hw:accounts:purge-reporter-links';

    protected $description = 'Forget who reported problems that were resolved 90 days ago (docs/12 §15)';

    public function handle(PurgeReporterLinks $purge, TenantManager $tenancy): int
    {
        $tenants = Tenant::query()
            ->whereIn('status', [TenantStatus::Active->value, TenantStatus::Maintenance->value])
            ->orderBy('id')
            ->get();

        $purged = 0;
        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $purged += $tenancy->run($tenant, fn (): int => $purge->handle(), allowInactive: true);
            } catch (Throwable $failure) {
                $failed++;

                $this->warn(sprintf(
                    'Could not purge reporter links in %s: %s',
                    $tenant->tenant_key,
                    $failure->getMessage(),
                ));
            }
        }

        $read = $tenants->count() - $failed;

        $this->info(sprintf(
            'Let go of %d reporter link(s) past %d days across %d municipalit%s%s.',
            $purged,
            PurgeReporterLinks::DAYS,
            $read,
            $read === 1 ? 'y' : 'ies',
            $failed > 0 ? sprintf(' (%d could not be read)', $failed) : '',
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
