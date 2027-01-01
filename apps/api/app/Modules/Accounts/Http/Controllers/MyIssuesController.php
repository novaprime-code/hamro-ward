<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Http\Resources\MyIssueDetailResource;
use App\Modules\Accounts\Http\Resources\MyIssueResource;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Geography\Support\LocalLevelPath;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Issues\Support\TrackingCodeTenant;
use App\Modules\Moderation\Actions\AppealRefusal;
use App\Modules\Moderation\Models\IssueAppeal;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A citizen's own reports (`HW-E30-F03-T01`; FR-ACC-06, docs/12 §14).
 *
 * Two endpoints with two different sources, and the split is the design:
 *
 *  - the LIST reads central's `user_issue_index` and opens no municipality at
 *    all. One account can report in several, and looping over them in a
 *    request handler is prohibited outright (docs/12 §4.4); the index exists
 *    so that this screen is one query however many municipalities a person
 *    has reported in.
 *  - the DETAIL opens the one municipality that holds the report and checks
 *    `reporter_user_id` THERE. Central's row is a cache, and a cache must
 *    never be what decides who may read something: a stale row — written
 *    before a retention purge unlinked the reporter, say — would otherwise
 *    hand a report to somebody the municipality no longer links to it.
 *
 * Everything here is `private, no-store`. A list of what one person has
 * reported is as identifying as a list of where they live, and a shared cache
 * holding one of these responses would be a shared cache holding that.
 */
final class MyIssuesController
{
    /**
     * How many reports one page of the list carries. Not `issues.page_size`:
     * that is how many approved reports a ward page shows to the public, and
     * tying a citizen's own list to it would mean one number doing two jobs.
     * A person who has filed more than this has filed a great many.
     */
    private const PER_PAGE = 25;

    public function __construct(private readonly TenantManager $tenancy) {}

    /**
     * Every report this account has filed, newest activity first, across every
     * municipality (docs/12 §14).
     *
     * Ordered by `updated_at`, not by when it was reported: the thing a person
     * opens this screen for is what has MOVED — a report approved this
     * morning, a refusal they have not read yet — and a report filed a month
     * ago that was decided today belongs at the top.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->citizen($request);

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $page = (int) ($validated['page'] ?? 1);

        $query = UserIssueIndexEntry::query()->where('user_id', $user->id);

        $entries = (clone $query)
            /*
             * The ward and its local level in one go. Without this the list is
             * an N+1 of two queries per row — the screen groups by
             * municipality, so every row needs both.
             */
            ->with('ward.parent.parent')
            ->orderByDesc('updated_at')
            ->limit(self::PER_PAGE)
            ->offset(($page - 1) * self::PER_PAGE)
            ->get();

        return response()->json([
            'data' => MyIssueResource::collection($entries)->resolve(),
            'meta' => [
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'total' => (clone $query)->count(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * One of this account's own reports, in full, from the municipality that
     * holds it (docs/12 §14).
     *
     * Reached by tracking code, so the address a citizen already has — the one
     * on their receipt — works here too.
     *
     * Unlike the public read, this does NOT require the municipality to be
     * publicly listed. Nothing on this response is public: it is one person
     * being shown what they themselves wrote. A municipality unpublished after
     * a restructure would otherwise take its reporters' own reports away from
     * them, which is a worse answer than showing somebody their own words.
     *
     * Every failure is the same 404 — unknown code, no such report, a report
     * somebody else filed. Telling them apart would turn this endpoint into a
     * way of asking "did anyone report this, and was it them?" about any code.
     */
    public function show(Request $request, string $publicId): JsonResponse
    {
        return $this->ownReport($request, $publicId);
    }

    /**
     * POST /api/v1/me/issues/{public_id}/appeal — "that was a mistake"
     * (HW-E15-F02-T03, FR-ISS-15).
     *
     * Answers with the report as it now stands, so the screen redraws from
     * what happened rather than from what it assumes happened.
     */
    public function appeal(Request $request, string $publicId, AppealRefusal $appeal): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:'.IssueAppeal::MAX_MESSAGE],
        ]);

        return $this->ownReport(
            $request,
            $publicId,
            fn (Issue $issue) => $appeal->handle($issue, $validated['message']),
        )->setStatusCode(201);
    }

    /**
     * One report, once its municipality has confirmed it is this person's.
     *
     * @param  (callable(Issue): mixed)|null  $act  what to do to it before answering
     */
    private function ownReport(Request $request, string $publicId, ?callable $act = null): JsonResponse
    {
        $user = $this->citizen($request);

        $normalised = IssuePublicId::normalise($publicId);

        if ($normalised === null) {
            throw new NotFoundHttpException('You have no report with that code.');
        }

        [$tenant, $localLevel] = TrackingCodeTenant::for(
            $normalised,
            mustBePublished: false,
            notFound: 'You have no report with that code.',
        );

        $slugPath = LocalLevelPath::of($localLevel);

        return $this->tenancy->run($tenant, function () use ($normalised, $user, $slugPath, $localLevel, $act): JsonResponse {
            $issue = Issue::query()->where('public_id', $normalised)->first();

            /*
             * The ownership check, in the municipality's own database, against
             * the column the municipality maintains. This is the only thing
             * standing between one citizen and another's unpublished report,
             * so it is a strict comparison of the two ids and nothing cleverer.
             */
            if (! $issue instanceof Issue || $issue->reporter_user_id !== $user->id) {
                throw new NotFoundHttpException('You have no report with that code.');
            }

            if ($act !== null) {
                $act($issue);
                $issue->refresh();
            }

            /*
             * The ward, from the report. Not required to be published: the
             * reporter may read their own report about a ward that a
             * restructure has since closed, for the same reason the
             * municipality need not be listed.
             */
            $ward = TenantAdminUnit::query()->whereKey($issue->ward_id)->first();

            $issue->load('statusEvents', 'category', 'photos');

            return response()->json([
                'data' => MyIssueDetailResource::from(
                    $issue,
                    [
                        'number' => $ward?->ward_number,
                        'name' => ['ne' => $ward?->name_ne, 'en' => $ward?->name_en],
                        'slug_path' => $ward === null ? null : "{$slugPath}/{$ward->ward_number}",
                    ],
                    [
                        'slug_path' => $slugPath,
                        'name' => ['ne' => $localLevel->name_ne, 'en' => $localLevel->name_en],
                        'type' => $localLevel->local_level_type?->value,
                    ],
                ),
            ])->header('Cache-Control', 'private, no-store');
        });
    }

    /**
     * On the admin host the session belongs to a staff account, which has no
     * reports of its own and no business here — the same 404 MeController and
     * UserWardsController give.
     */
    private function citizen(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 404);

        return $user;
    }
}
