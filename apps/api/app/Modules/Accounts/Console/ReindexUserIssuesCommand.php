<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Actions\IndexUserIssue;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Console\Command;

/**
 * `hw:issues:reindex` — rebuilds central's index of citizens' own reports
 * from the municipalities that hold them (HW-E30-F03-T01, docs/12 §14).
 *
 * Needed because the index arrived after reporting did. Every report filed
 * before this deploy has an outbox event already stamped processed, so the
 * drain will never look at it again, and without a rebuild those reports
 * would be missing from their reporters' lists forever.
 *
 * It is also the repair tool. The index is a cache of tenant rows, and the
 * tenant is the truth, so any disagreement — a drain that crashed mid-batch,
 * a restore from backup, a bug in this code — is fixed by reading the rows
 * again rather than by reasoning about what the index ought to contain.
 *
 * Safe to run at any time: every write is the same upsert the drain makes, so
 * a rebuild concurrent with a drain converges on the tenant row either way.
 * Inactive municipalities are included on purpose — a suspended municipality
 * still holds reports whose reporters can still read their own list.
 */
final class ReindexUserIssuesCommand extends Command
{
    protected $signature = 'hw:issues:reindex {--tenant= : One municipality id, instead of every one}';

    protected $description = "Rebuild central's index of citizens' own reports from the municipalities";

    public function handle(TenantManager $tenancy, IndexUserIssue $index): int
    {
        $only = $this->option('tenant');

        $tenants = Tenant::query()
            ->when(is_string($only) && $only !== '', fn ($query) => $query->whereKey($only))
            ->orderBy('created_at')
            ->get();

        if ($tenants->isEmpty()) {
            $this->components->error(is_string($only) && $only !== ''
                ? "No municipality with id {$only}."
                : 'There are no municipalities to read.');

            return self::FAILURE;
        }

        $total = 0;

        foreach ($tenants as $tenant) {
            $read = $tenancy->run(
                $tenant,
                fn (): int => $index->rebuildCurrentTenant($tenant->id),
                allowInactive: true,
            );

            $this->components->twoColumnDetail($tenant->database_name, "{$read} report(s)");
            $total += $read;
        }

        $this->components->info("Read {$total} report(s) from {$tenants->count()} municipality/ies.");

        return self::SUCCESS;
    }
}
