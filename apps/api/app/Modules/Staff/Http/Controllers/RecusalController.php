<?php

declare(strict_types=1);

namespace App\Modules\Staff\Http\Controllers;

use App\Modules\Staff\Actions\AddRecusal;
use App\Modules\Staff\Actions\RemoveRecusal;
use App\Modules\Staff\Enums\RecusalScope;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\Recusal;
use App\Modules\Staff\Models\StaffUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Recusals (`HW-E13-F01-T04`, D-002 rule 4).
 *
 * GET    /api/v1/staff/me/recusals                      what I may not touch
 * POST   /api/v1/staff/me/recusals                      recuse myself
 * GET    /api/v1/staff/staff-users/{staff_user}/recusals operator admin
 * POST   /api/v1/staff/staff-users/{staff_user}/recusals operator admin
 * DELETE /api/v1/staff/recusals/{recusal}                operator admin
 *
 * The `me` routes exist because recusing yourself should be the easy path —
 * the person who knows that the ward chair is a relative is the person
 * concerned, and D-002 rule 4 is unenforceable if it depends on somebody
 * above them noticing first.
 *
 * Removing one is the operator admin's alone (see RemoveRecusal): taking on a
 * restriction needs nobody's permission, lifting one does.
 *
 * A recusal's reason is never returned. It can name a relative, who is a
 * person with no account here and no say in being recorded, so the API
 * reports only THAT a reason was given.
 */
final class RecusalController
{
    public function mine(Request $request): JsonResponse
    {
        return $this->json(['data' => $this->listFor($this->staff($request))]);
    }

    public function recuseMyself(Request $request, AddRecusal $add): JsonResponse
    {
        $staff = $this->staff($request);
        $validated = $this->validated($request);

        $add->handle(
            $staff,
            $staff,
            RecusalScope::from($validated['scope']),
            $validated['scope_id'],
            $validated['reason'] ?? null,
        );

        return $this->json(['data' => $this->listFor($staff)], 201);
    }

    public function index(Request $request, string $staffUserId): JsonResponse
    {
        $this->operatorAdmin($request);

        return $this->json(['data' => $this->listFor($this->target($staffUserId))]);
    }

    public function store(Request $request, string $staffUserId, AddRecusal $add): JsonResponse
    {
        $actor = $this->operatorAdmin($request);
        $staff = $this->target($staffUserId);
        $validated = $this->validated($request);

        $add->handle(
            $actor,
            $staff,
            RecusalScope::from($validated['scope']),
            $validated['scope_id'],
            $validated['reason'] ?? null,
        );

        return $this->json(['data' => $this->listFor($staff)], 201);
    }

    public function destroy(Request $request, string $recusalId, RemoveRecusal $remove): JsonResponse
    {
        $actor = $this->operatorAdmin($request);

        $recusal = Recusal::query()->whereKey($recusalId)->first();

        if ($recusal === null) {
            throw new NotFoundHttpException('No such recusal.');
        }

        $remove->handle($actor, $recusal);

        return $this->json(['data' => $this->listFor($this->target($recusal->staff_user_id))]);
    }

    /** @return list<array<string, mixed>> */
    private function listFor(StaffUser $staff): array
    {
        return Recusal::query()
            ->where('staff_user_id', $staff->id)
            ->orderBy('created_at')
            ->get()
            ->map(fn (Recusal $recusal): array => [
                'id' => $recusal->id,
                'scope' => $recusal->scope->value,
                'scope_id' => $recusal->scope_id,
                'has_reason' => $recusal->reason !== null,
                'created_at' => $recusal->created_at->toAtomString(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{scope: string, scope_id: string, reason?: string}
     */
    private function validated(Request $request): array
    {
        /** @var array{scope: string, scope_id: string, reason?: string} $validated */
        $validated = $request->validate([
            'scope' => ['required', 'string', Rule::enum(RecusalScope::class)],
            'scope_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return $validated;
    }

    private function target(string $staffUserId): StaffUser
    {
        $staff = StaffUser::query()->whereKey($staffUserId)->first();

        if ($staff === null) {
            throw new NotFoundHttpException('No such member of staff.');
        }

        return $staff;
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
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
