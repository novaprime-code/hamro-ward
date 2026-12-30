<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Geography\Support\PublishedWard;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Http\Resources\PublicIssueResource;
use App\Modules\Issues\Models\TenantIssueCategory;
use App\Modules\Issues\Queries\ApprovedIssues;
use App\Modules\Issues\Support\IssuePublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The approved reports about a ward, and one of them (`HW-E11-F01-T03`;
 * FR-ISS-05, FR-ISS-08, FR-ISS-09).
 *
 * Public and cacheable, like the rest of the read path. A pending or rejected
 * report is a 404 here, not a 403: the two are indistinguishable from outside
 * on purpose, because "this report exists but you may not see it" tells a
 * reader that somebody reported something about their street and that a
 * moderator has not approved it, which is exactly the fact moderation exists
 * to hold back.
 */
final class WardIssuesController
{
    public function index(Request $request, ApprovedIssues $approved): JsonResponse
    {
        $ward = PublishedWard::numbered((int) $request->route('ward'));

        $perPage = (int) config('issues.page_size');

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:500'],
            /*
             * Not checked against the catalogue: a category nobody has
             * reported in and one that does not exist are the same empty
             * answer to a reader, and an old link should not become an error
             * because a category was retired.
             */
            'category' => ['sometimes', 'string', 'max:64'],
            'status' => ['sometimes', Rule::enum(LifecycleStatus::class)],
        ]);

        $page = (int) ($validated['page'] ?? 1);

        $category = $validated['category'] ?? null;
        $status = isset($validated['status']) ? LifecycleStatus::from($validated['status']) : null;

        $issues = $approved->forWard($ward->id, $perPage, ($page - 1) * $perPage, $category, $status);

        return response()->json([
            'data' => PublicIssueResource::collection($issues)->resolve(),
            'meta' => [
                'ward_number' => $ward->ward_number,
                'page' => $page,
                'per_page' => $perPage,
                // What the filters found, so paging counts the right list.
                'total' => $approved->countForWard($ward->id, $category, $status),
                /*
                 * What there is to filter by, always for the whole ward: were
                 * it narrowed too, choosing one category would remove every
                 * other from the list a reader changes their mind with.
                 */
                'filters' => [
                    'categories' => $approved->categoriesInWard($ward->id)
                        ->map(fn (TenantIssueCategory $one): array => [
                            'key' => $one->key,
                            'label' => ['ne' => $one->label_ne, 'en' => $one->label_en],
                        ])
                        ->values()
                        ->all(),
                    'statuses' => array_map(
                        fn (LifecycleStatus $one): string => $one->value,
                        $approved->statusesInWard($ward->id),
                    ),
                ],
            ],
        ]);
    }

    public function show(Request $request, ApprovedIssues $approved): JsonResponse
    {
        $ward = PublishedWard::numbered((int) $request->route('ward'));

        /*
         * The code in the URL is normalised before it is looked up, so a
         * tracking code typed by hand works: lower case, Crockford's
         * look-alikes (I and L for 1, O for 0) mapped back, stray spaces and
         * dashes tolerated. A code that cannot be one is a 404 before any
         * query runs.
         */
        $publicId = IssuePublicId::normalise((string) $request->route('public_id'));

        $issue = $publicId === null ? null : $approved->one($ward->id, $publicId);

        if ($issue === null) {
            throw new NotFoundHttpException('No published report with that code in this ward.');
        }

        return response()->json([
            'data' => [
                ...(new PublicIssueResource($issue))->resolve(),

                'timeline' => PublicIssueResource::timeline($issue),
            ],
        ]);
    }
}
