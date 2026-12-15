<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Models\AdminUnit;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Geography\Support\LocalLevelPath;
use App\Modules\Issues\Http\Resources\PublicIssueResource;
use App\Modules\Issues\Queries\ApprovedIssues;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantSchema;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * One approved report, found by its tracking code alone (`HW-E11-F02-T03`;
 * FR-ISS-08, FR-ISS-09).
 *
 * This is the endpoint behind `/ne/issue/{code}` — the address on the receipt,
 * and the one a citizen reads out at a ward office. It is the only public read
 * that does not carry its municipality in the path, because the code carries
 * it instead: the first four characters are the start of the tenant key, and
 * central keeps that prefix unique (tenants_key_prefix_unique). So the lookup
 * is one central row and then one tenant query, never a sweep across every
 * municipality's database.
 *
 * It answers the whole report rather than only its address. A redirect would
 * be tidier, but it would also cost a second round trip on the connection this
 * project is built for (docs/09 §17), to tell the caller something the first
 * answer already knew.
 *
 * The refusals mirror ResolveTenant deliberately, because a code is just
 * another way of naming a municipality:
 *
 *  - a malformed code, an unknown prefix, an unpublished municipality, or no
 *    approved report with that code → 404, all of them indistinguishable. A
 *    "this code exists but is not approved yet" would tell anyone holding a
 *    code that a report was made and is still being looked at.
 *  - a municipality in maintenance, or on a schema this code was not written
 *    against → 503 with Retry-After, because it genuinely does exist.
 */
final class IssueByCodeController
{
    public function __construct(private readonly TenantManager $tenancy) {}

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

    public function __invoke(Request $request, ApprovedIssues $approved): JsonResponse
    {
        $publicId = IssuePublicId::normalise((string) $request->route('public_id'));
        $prefix = $publicId === null ? null : IssuePublicId::tenantPrefix($publicId);

        if ($publicId === null || $prefix === null) {
            throw new NotFoundHttpException('That is not a tracking code.');
        }

        $tenant = Tenant::query()
            ->whereRaw('left(tenant_key, 4) = ?', [$prefix])
            ->first();

        if ($tenant === null) {
            throw new NotFoundHttpException('No report with that code.');
        }

        // Published, current, and a local level — the same three questions
        // ResolveTenant asks of a path, asked here of a tenant row.
        $localLevel = AdminUnit::query()
            ->publiclyVisible()
            ->where('level', AdminLevel::LocalLevel->value)
            ->whereKey($tenant->admin_unit_id)
            ->first();

        if ($localLevel === null) {
            throw new NotFoundHttpException('No report with that code.');
        }

        if (! $tenant->isActive() || $tenant->schema_version !== self::expectedSchema()) {
            throw new ServiceUnavailableHttpException(
                300,
                'This municipality is temporarily unavailable while its data is being updated.',
            );
        }

        $slugPath = LocalLevelPath::of($localLevel);

        return $this->tenancy->run($tenant, function () use ($approved, $publicId, $slugPath, $localLevel): JsonResponse {
            $issue = $approved->byPublicId($publicId);

            if ($issue === null) {
                throw new NotFoundHttpException('No report with that code.');
            }

            /*
             * The ward comes from the report, not from the URL, so the answer
             * says where the problem is and the caller can link to the ward
             * page. A ward that is no longer published is a 404 for the same
             * reason an unpublished municipality is: the report's address
             * would point at a page that is not there.
             */
            $ward = TenantAdminUnit::query()
                ->publiclyVisible()
                ->where('level', 'ward')
                ->whereKey($issue->ward_id)
                ->first();

            if ($ward === null) {
                throw new NotFoundHttpException('No report with that code.');
            }

            return response()->json([
                'data' => [
                    ...(new PublicIssueResource($issue))->resolve(),
                    'timeline' => PublicIssueResource::timeline($issue),
                    'ward' => [
                        'number' => $ward->ward_number,
                        'name' => ['ne' => $ward->name_ne, 'en' => $ward->name_en],
                        'slug_path' => "{$slugPath}/{$ward->ward_number}",
                    ],
                    'local_level' => [
                        'slug_path' => $slugPath,
                        'name' => ['ne' => $localLevel->name_ne, 'en' => $localLevel->name_en],
                        'type' => $localLevel->local_level_type?->value,
                    ],
                ],
            ]);
        });
    }
}
