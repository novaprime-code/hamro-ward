<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Geography\Support\PublishedWard;
use App\Modules\Issues\Http\Resources\PublicIssueResource;
use App\Modules\Issues\Queries\ApprovedIssues;
use App\Modules\Issues\Support\IssuePublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        ]);

        $page = (int) ($validated['page'] ?? 1);

        $issues = $approved->forWard($ward->id, $perPage, ($page - 1) * $perPage);

        return response()->json([
            'data' => PublicIssueResource::collection($issues)->resolve(),
            'meta' => [
                'ward_number' => $ward->ward_number,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $approved->countForWard($ward->id),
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

                /*
                 * The timeline (FR-ISS-08), on the detail page only: it is
                 * the record of what was said about this problem and when,
                 * and a list of twenty reports does not need twenty of them.
                 *
                 * Notes are shown in both languages when both exist. The
                 * actor is NOT named: who moderated a report is staff
                 * information, and "the municipality acknowledged this" is
                 * the public fact.
                 */
                'timeline' => $issue->statusEvents->map(fn ($event): array => [
                    'from_status' => $event->from_status?->value,
                    'to_status' => $event->to_status->value,
                    'note' => ['ne' => $event->note_ne, 'en' => $event->note_en],
                    'at' => $event->created_at->toIso8601String(),
                ])->values()->all(),
            ],
        ]);
    }
}
