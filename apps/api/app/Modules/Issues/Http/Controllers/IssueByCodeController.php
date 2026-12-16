<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Geography\Support\LocalLevelPath;
use App\Modules\Issues\Http\Resources\PublicIssueResource;
use App\Modules\Issues\Queries\ApprovedIssues;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Issues\Support\TrackingCodeTenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
 * The refusals are TrackingCodeTenant's, which mirror ResolveTenant: a
 * malformed code, an unknown prefix or an unpublished municipality is a 404,
 * and so is a code with no approved report behind it — all indistinguishable,
 * because "this code exists but is not approved yet" would tell anyone holding
 * a code that a report was made and is still being looked at.
 */
final class IssueByCodeController
{
    public function __construct(private readonly TenantManager $tenancy) {}

    public function __invoke(Request $request, ApprovedIssues $approved): JsonResponse
    {
        $publicId = IssuePublicId::normalise((string) $request->route('public_id'));

        if ($publicId === null) {
            throw new NotFoundHttpException('That is not a tracking code.');
        }

        [$tenant, $localLevel] = TrackingCodeTenant::for(
            $publicId,
            mustBePublished: true,
            notFound: 'No report with that code.',
        );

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
