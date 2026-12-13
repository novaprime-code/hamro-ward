<?php

declare(strict_types=1);

namespace App\Modules\Staff\Http\Controllers;

use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\ReviewAffiliationDeclaration;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\AffiliationDeclaration;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Staff\Support\StaffAffiliation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Affiliation declarations (`HW-E13-F01-T04`, D-002, docs/01 §8.2).
 *
 * GET  /api/v1/staff/me/affiliation            own declaration
 * PUT  /api/v1/staff/me/affiliation            declare, or re-declare
 * GET  /api/v1/staff/affiliations              operator admin: everyone's
 * POST /api/v1/staff/affiliations/{staff_user}/review
 *
 * TWO AUDIENCES, AND THE DIFFERENCE MATTERS. A member of staff sees their own
 * declaration in full, because they wrote it. An operator admin sees
 * everyone's, including the details, because D-002 gives them the job of
 * assigning restricted roles with that knowledge. NOBODY ELSE SEES ANY OF IT:
 * there is no endpoint on which one moderator can read another's affiliation,
 * which is what "declared privately to the operator" has to mean in code.
 *
 * Every response here is `private, no-store`. This is the most sensitive data
 * the product holds and none of it belongs in a shared cache.
 */
final class AffiliationController
{
    public function show(Request $request, StaffAffiliation $affiliation): JsonResponse
    {
        $staff = $this->staff($request);
        $declaration = $affiliation->declarationFor($staff);

        return $this->json([
            'data' => $declaration === null
                ? null
                : $this->asOwner($declaration),
        ]);
    }

    public function update(Request $request, DeclareAffiliation $declare): JsonResponse
    {
        $staff = $this->staff($request);

        $validated = $request->validate([
            'has_affiliation' => ['required', 'boolean'],
            /*
             * An allowlist, not a free-form bag. Whatever is accepted here is
             * encrypted and kept, so the shape is fixed at the edge: a client
             * cannot turn this into general-purpose private storage about a
             * volunteer.
             */
            'details' => ['nullable', 'array:party_id,organization,role,since'],
            'details.party_id' => ['nullable', 'uuid'],
            'details.organization' => ['nullable', 'string', 'max:200'],
            'details.role' => ['nullable', 'string', 'max:200'],
            'details.since' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        $declaration = $declare->handle(
            $staff,
            (bool) $validated['has_affiliation'],
            $validated['details'] ?? null,
        );

        return $this->json(['data' => $this->asOwner($declaration)]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->operatorAdmin($request);

        $declarations = AffiliationDeclaration::query()
            ->with('staffUser:id,name,email')
            ->orderBy('declared_at')
            ->get();

        return $this->json([
            'data' => $declarations
                ->map(fn (AffiliationDeclaration $declaration): array => [
                    'staff_user_id' => $declaration->staff_user_id,
                    'name' => $declaration->staffUser->name,
                    'email' => $declaration->staffUser->email,
                    ...$this->asOwner($declaration),
                ])
                ->values()
                ->all(),
            /*
             * The operator admin's real question is not "who is affiliated?"
             * but "whose declaration have I not read yet?", so the count that
             * answers it is here rather than left to be worked out from the
             * list.
             */
            'meta' => ['awaiting_review' => $declarations->whereNull('reviewed_at')->count()],
        ]);
    }

    public function review(Request $request, string $staffUserId, ReviewAffiliationDeclaration $review): JsonResponse
    {
        $actor = $this->staff($request);

        $declaration = AffiliationDeclaration::query()
            ->where('staff_user_id', $staffUserId)
            ->first();

        if ($declaration === null) {
            throw new NotFoundHttpException('That member of staff has not declared anything yet.');
        }

        $review->handle($actor, $declaration);

        return $this->json(['data' => $this->asOwner($declaration->refresh())]);
    }

    /**
     * The declaration as the person it is about — or an operator admin — may
     * read it, details included, built key by key.
     *
     * @return array<string, mixed>
     */
    private function asOwner(AffiliationDeclaration $declaration): array
    {
        return [
            'has_affiliation' => $declaration->has_affiliation,
            'details' => $declaration->details,
            'declared_at' => $declaration->declared_at->toAtomString(),
            'reviewed_at' => $declaration->reviewed_at?->toAtomString(),
        ];
    }

    private function staff(Request $request): StaffUser
    {
        $staff = $request->user();

        abort_unless($staff instanceof StaffUser, 404);

        return $staff;
    }

    /**
     * 403 as a problem document rather than an abort, so that a staff
     * screen reads one vocabulary from this module: every refusal here
     * carries a type it can branch on (docs/06 §16).
     */
    private function operatorAdmin(Request $request): StaffUser
    {
        $staff = $this->staff($request);

        if (! $staff->isOperatorAdmin()) {
            throw StaffAuthorityException::notOperatorAdmin();
        }

        return $staff;
    }

    /** @param  array<string, mixed>  $payload */
    private function json(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
