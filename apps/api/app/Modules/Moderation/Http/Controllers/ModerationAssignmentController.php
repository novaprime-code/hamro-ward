<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Controllers;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Moderation\Http\Resources\ModerationItemResource;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * PUT    /api/v1/staff/tenants/{tenant_key}/moderation/items/{item}/assignment
 * DELETE /api/v1/staff/tenants/{tenant_key}/moderation/items/{item}/assignment
 *
 * Who is working on this (`HW-E14-F01-T03`, FR-MOD-01).
 *
 * A moderator takes an item, or puts it back. There is no endpoint for
 * assigning work TO somebody else, and that is a decision rather than an
 * omission: a rota of two volunteers a day (`HW-E14-F03-T02`) does not need a
 * dispatcher, and an assignment somebody else made is an assignment that sits
 * untouched while its target is away — which is indistinguishable, from the
 * queue, from an item nobody has looked at.
 *
 * Taking an item somebody else holds is refused with 409 rather than silently
 * reassigning: two people have opened the same report, and the one who is
 * second should be told so while they can still pick a different one.
 *
 * Assignment is NOT a decision and leaves no row in `moderation_decisions`,
 * which records what was decided about a citizen's report. It is audited,
 * because "who had this when it went wrong" is a real question.
 */
final class ModerationAssignmentController
{
    public const AUDIT_ASSIGNED = 'moderation.item.assigned';

    public const AUDIT_RELEASED = 'moderation.item.released';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function take(Request $request): JsonResponse
    {
        [$item, $staff] = $this->context($request);

        if ($item->assigned_to !== null && $item->assigned_to !== $staff->id) {
            abort(409, 'Somebody else is working on this item.');
        }

        if ($item->assigned_to === null) {
            $this->write($item, $staff, $staff->id, self::AUDIT_ASSIGNED);
        }

        return $this->answer($item);
    }

    public function release(Request $request): JsonResponse
    {
        [$item, $staff] = $this->context($request);

        /*
         * An operator admin can free an item its holder has gone quiet on —
         * the one case where somebody else's assignment is touched, and the
         * least invasive one, because it only ever returns work to the pool.
         */
        if ($item->assigned_to !== null && $item->assigned_to !== $staff->id && ! $staff->isOperatorAdmin()) {
            abort(409, 'Somebody else is working on this item.');
        }

        if ($item->assigned_to !== null) {
            $this->write($item, $staff, null, self::AUDIT_RELEASED);
        }

        return $this->answer($item);
    }

    /**
     * @return array{0: ModerationItem, 1: StaffUser}
     */
    private function context(Request $request): array
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless($tenant instanceof Tenant, 404);

        $staff = $request->user();
        abort_unless($staff instanceof StaffUser, 404);

        Gate::authorize('moderate', $tenant);

        /*
         * By name: {tenant_key} comes first in the URL, and a positional
         * string parameter would be handed that instead of the item.
         */
        $item = ModerationItem::query()->find((string) $request->route('item'));
        abort_if($item === null, 404, 'No such item in this municipality.');

        return [$item, $staff];
    }

    private function write(ModerationItem $item, StaffUser $staff, ?string $to, string $action): void
    {
        DB::connection((string) config('tenancy.tenant_connection'))->transaction(function () use ($item, $staff, $to, $action): void {
            $before = $item->assigned_to;

            $item->assigned_to = $to;
            $item->save();

            $this->audit->tenant(
                actor: ActorType::Staff,
                action: $action,
                subjectType: $item->subject_type->value,
                subjectId: $item->subject_id,
                changes: [
                    'moderation_item_id' => $item->id,
                    'before' => $before,
                    'after' => $to,
                ],
                actorId: $staff->id,
            );
        });
    }

    private function answer(ModerationItem $item): JsonResponse
    {
        return response()->json(['data' => ModerationItemResource::row($item->refresh())])
            ->header('Cache-Control', 'private, no-store');
    }
}
