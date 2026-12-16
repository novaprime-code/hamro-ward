<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Models\AdminUnit;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantSchema;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Which municipality a tracking code belongs to (`HW-E11-F02-T03`,
 * `HW-E30-F03-T01`).
 *
 * The first four characters of a public id are the start of the tenant key,
 * and central keeps that prefix unique (tenants_key_prefix_unique), so a code
 * names exactly one municipality. The lookup is one central row — never a
 * sweep across every municipality's database, which docs/12 §4.4 prohibits in
 * a request handler.
 *
 * Two endpoints resolve a code: the public one behind `/ne/issue/{code}`, and
 * the reporter's own at `/api/v1/me/issues/{code}`. They differ in one
 * question only, which is the argument below, and sharing everything else
 * means the 503 rule cannot drift between them.
 *
 * The refusals mirror ResolveTenant, because a code is just another way of
 * naming a municipality: a code that cannot be one, or that names none, is a
 * 404; one whose municipality is mid-migration or in maintenance is a 503
 * with Retry-After, because it genuinely does exist.
 */
final class TrackingCodeTenant
{
    /**
     * The newest tenant migration this deployment ships, read from disk once
     * per process — the same memoisation ResolveTenant does, for the same
     * reason: the set of migration files only changes with a new image.
     */
    private static function expectedSchema(): ?string
    {
        static $expected = false;

        if ($expected === false) {
            $expected = TenantSchema::expectedVersion();
        }

        return $expected;
    }

    /**
     * @param  bool  $mustBePublished  Whether the municipality has to be
     *                                 publicly listed. True for a public
     *                                 read: a report's address would
     *                                 otherwise point at a page that is not
     *                                 there. False for the reporter's own
     *                                 report, which is not a public page at
     *                                 all — see MyIssuesController.
     * @param  string  $notFound  What a 404 says. The caller's wording, so
     *                            that a public read and a private one do not
     *                            have to describe each other's case.
     * @return array{0: Tenant, 1: AdminUnit} The municipality and its local
     *                                        level.
     */
    public static function for(string $publicId, bool $mustBePublished, string $notFound): array
    {
        $prefix = IssuePublicId::tenantPrefix($publicId);

        if ($prefix === null) {
            throw new NotFoundHttpException($notFound);
        }

        $tenant = Tenant::query()
            ->whereRaw('left(tenant_key, 4) = ?', [$prefix])
            ->first();

        if ($tenant === null) {
            throw new NotFoundHttpException($notFound);
        }

        $localLevel = AdminUnit::query()
            ->when($mustBePublished, fn ($query) => $query->publiclyVisible())
            ->where('level', AdminLevel::LocalLevel->value)
            ->whereKey($tenant->admin_unit_id)
            ->first();

        if ($localLevel === null) {
            throw new NotFoundHttpException($notFound);
        }

        if (! $tenant->isActive() || $tenant->schema_version !== self::expectedSchema()) {
            throw new ServiceUnavailableHttpException(
                300,
                'This municipality is temporarily unavailable while its data is being updated.',
            );
        }

        return [$tenant, $localLevel];
    }
}
