<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Support\Turnstile;
use App\Modules\Issues\Actions\ConfirmIssue;
use App\Modules\Issues\Actions\FlagIssue;
use App\Modules\Issues\Enums\FlagReason;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Queries\ApprovedIssues;
use App\Modules\Issues\Support\ClientFingerprint;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Issues\Support\TrackingCodeTenant;
use App\Modules\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a reader may do about a published report without an account
 * (`HW-E11-F03-T02`, `HW-E11-F04`; FR-ISS-13, FR-ISS-14).
 *
 *   POST /api/v1/issues/{public_id}/flags
 *   POST /api/v1/issues/{public_id}/confirmations
 *
 * The municipality comes from the tracking code, exactly as it does for the
 * page these sit on (IssueByCodeController), and a code with no PUBLISHED
 * report behind it is the same 404: otherwise either address would tell a
 * guesser that a report exists and is still being looked at.
 */
final class ReaderActionController
{
    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly ApprovedIssues $approved,
        private readonly Turnstile $turnstile,
    ) {}

    public function flag(Request $request, FlagIssue $flag): JsonResponse
    {
        /** @var array{reason: string, details?: string|null} $input */
        $input = $request->validate([
            'reason' => ['required', 'string', Rule::enum(FlagReason::class)],
            'details' => ['nullable', 'required_if:reason,other', 'string', 'max:'.(int) config('issues.flags.max_details_length')],
            'turnstile_token' => ['sometimes', 'nullable', 'string'],
        ]);

        $this->assertHuman($request);

        $this->onPublishedReport($request, fn (Issue $issue) => $flag->handle(
            $issue,
            FlagReason::from($input['reason']),
            $input['details'] ?? null,
            ClientFingerprint::of($request),
            ClientFingerprint::ofAddress($request),
        ));

        return $this->answer([
            'received' => true,
            // From the config the item's due date is set from, so the page
            // cannot promise something the queue does not.
            'review_hours' => (int) config('moderation.turnaround_hours.flags', 24),
        ], 201);
    }

    public function confirm(Request $request, ConfirmIssue $confirm): JsonResponse
    {
        $request->validate(['turnstile_token' => ['sometimes', 'nullable', 'string']]);

        $this->assertHuman($request);

        $user = $request->user();

        $count = $this->onPublishedReport($request, fn (Issue $issue): int => $confirm->handle(
            $issue,
            $user instanceof User ? $user->id : null,
            ClientFingerprint::of($request),
            ClientFingerprint::ofAddress($request),
        ));

        return $this->answer(['confirmations_count' => $count]);
    }

    private function assertHuman(Request $request): void
    {
        $token = $request->input('turnstile_token');

        if (! $this->turnstile->verify(is_string($token) ? $token : null, $request->ip())) {
            throw ValidationException::withMessages([
                'turnstile_token' => 'That check did not pass. Please try again.',
            ]);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Issue): T  $act
     * @return T
     */
    private function onPublishedReport(Request $request, Closure $act): mixed
    {
        $publicId = IssuePublicId::normalise((string) $request->route('public_id'));

        if ($publicId === null) {
            throw new NotFoundHttpException('That is not a tracking code.');
        }

        [$tenant] = TrackingCodeTenant::for($publicId, mustBePublished: true, notFound: 'No report with that code.');

        return $this->tenancy->run($tenant, function () use ($publicId, $act): mixed {
            $issue = $this->approved->byPublicId($publicId);

            if ($issue === null) {
                throw new NotFoundHttpException('No report with that code.');
            }

            return $act($issue);
        });
    }

    /** @param  array<string, mixed>  $data */
    private function answer(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
