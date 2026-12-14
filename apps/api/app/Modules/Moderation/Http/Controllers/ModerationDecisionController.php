<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Controllers;

use App\Modules\Moderation\Actions\RecordModerationDecision;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\RejectionReason;
use App\Modules\Moderation\Http\Resources\ModerationItemResource;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Moderation\Support\ModerationAuthority;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/staff/tenants/{tenant_key}/moderation/items/{item}/decisions
 *
 * Records one decision (`HW-E14-F01-T03`; FR-MOD-02, FR-MOD-04, FR-MOD-06).
 *
 * THIS CONTROLLER DECIDES NOTHING. It checks that the caller holds the
 * moderator role in this municipality, turns the request body into enums, and
 * hands the whole thing to RecordModerationDecision, which owns every rule
 * D-002 and FR-MOD impose. Validation here is about the SHAPE of the request
 * — is `decision` a decision at all — and never about whether it is allowed,
 * because a rule enforced in a controller is a rule the next entry point will
 * not have.
 *
 * The response is the item as it now stands, including the refreshed
 * authority block: after a proposal the same moderator must see that the
 * buttons have changed, and a screen that has to re-fetch to learn that is a
 * screen that will double-submit.
 */
final class ModerationDecisionController
{
    public function store(
        Request $request,
        RecordModerationDecision $record,
        ModerationAuthority $authority,
    ): JsonResponse {
        $tenant = $this->tenant($request);
        $staff = $this->staff($request);

        /*
         * `moderate` — the moderator role in THIS municipality, or
         * operator_admin. A verifier may read the queue and may not decide it
         * (docs/12 §11.5): the roles are not a hierarchy.
         */
        Gate::authorize('moderate', $tenant);

        /*
         * Read by NAME: the route carries {tenant_key} too, and Laravel hands
         * scalar route parameters to a controller in the order the URL
         * declares them — so a positional string would receive the tenant key.
         */
        $item = ModerationItem::query()->find((string) $request->route('item'));

        abort_if($item === null, 404, 'No such item in this municipality.');

        $validated = $request->validate([
            'decision' => ['required', Rule::enum(ModerationDecisionType::class)],
            'proposes' => ['nullable', Rule::enum(ModerationDecisionType::class)],
            'reason_code' => ['nullable', Rule::enum(RejectionReason::class)],
            // The same ceiling as the column's CHECK. A note longer than this
            // is a conversation, and belongs wherever the team has those.
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $decision = $record->handle(
            item: $item,
            actor: $staff,
            decision: ModerationDecisionType::from((string) $validated['decision']),
            proposes: isset($validated['proposes'])
                ? ModerationDecisionType::from((string) $validated['proposes'])
                : null,
            reason: isset($validated['reason_code'])
                ? RejectionReason::from((string) $validated['reason_code'])
                : null,
            note: $validated['note'] ?? null,
        );

        $item->refresh();

        return response()->json([
            'data' => [
                'decision' => ModerationItemResource::decision($decision),
                'item' => ModerationItemResource::detail(
                    $item,
                    $authority->summary($item, $staff),
                    $authority->availableDecisions($item, $staff),
                ),
            ],
        ], 201)->header('Cache-Control', 'private, no-store');
    }

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->attributes->get('tenant');

        abort_unless($tenant instanceof Tenant, 404);

        return $tenant;
    }

    private function staff(Request $request): StaffUser
    {
        $staff = $request->user();

        abort_unless($staff instanceof StaffUser, 404);

        return $staff;
    }
}
