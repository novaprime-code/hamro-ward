<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Http\Controllers;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Corrections\Models\Correction;
use App\Modules\Corrections\Models\CorrectionNote;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Exceptions\ModerationRefused;
use App\Modules\Moderation\Http\Resources\ModerationItemResource;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Moderation\Support\ModerationAuthority;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * PUT and DELETE …/moderation/items/{item}/note — the public "corrected on"
 * line for an accepted correction (FR-COR-03).
 *
 * Separate from the decision (`D-130`): accepting a correction says the reader
 * was right, and the record is changed afterwards. A note written with the
 * decision would announce a change nobody had made yet.
 */
final class CorrectionNoteController
{
    /** Tells central the page changed, so its cached copy is dropped. */
    public const NOTED = 'correction.noted';

    public const AUDIT_WRITTEN = 'correction.note.written';

    public const AUDIT_REMOVED = 'correction.note.removed';

    public function __construct(
        private readonly ModerationAuthority $authority,
        private readonly RecordOutboxEvent $outbox,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function update(Request $request): JsonResponse
    {
        [$item, $staff, $correction] = $this->context($request);

        if ($correction->state !== ModerationState::Approved) {
            throw ModerationRefused::correctionNotAccepted();
        }

        if (! $correction->canCarryANote()) {
            throw ModerationRefused::noRecordForANote();
        }

        $validated = $request->validate([
            'summary_ne' => ['required', 'string', 'max:'.CorrectionNote::MAX_SUMMARY],
            'summary_en' => ['required', 'string', 'max:'.CorrectionNote::MAX_SUMMARY],
        ]);

        $this->transaction(function () use ($correction, $staff, $validated): void {
            CorrectionNote::query()->updateOrCreate(
                ['correction_id' => $correction->id],
                [
                    'subject_type' => $correction->subject_type,
                    'subject_id' => $correction->subject_id,
                    'summary_ne' => $validated['summary_ne'],
                    'summary_en' => $validated['summary_en'],
                    'written_by' => $staff->id,
                ],
            );

            // The text is copied: it is staff's own public sentence, and what
            // the page said on a given day is what this trail is for.
            $this->record($correction, $staff, self::AUDIT_WRITTEN, ['after' => $validated]);
        });

        return $this->answer($item, $staff);
    }

    public function destroy(Request $request): JsonResponse
    {
        [$item, $staff, $correction] = $this->context($request);

        $note = CorrectionNote::query()->where('correction_id', $correction->id)->first();

        if ($note !== null) {
            $this->transaction(function () use ($note, $correction, $staff): void {
                $note->delete();

                $this->record($correction, $staff, self::AUDIT_REMOVED, [
                    'before' => ['summary_ne' => $note->summary_ne, 'summary_en' => $note->summary_en],
                ]);
            });
        }

        return $this->answer($item, $staff);
    }

    /** @return array{0: ModerationItem, 1: StaffUser, 2: Correction} */
    private function context(Request $request): array
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless($tenant instanceof Tenant, 404);

        $staff = $request->user();
        abort_unless($staff instanceof StaffUser, 404);

        Gate::authorize('moderate', $tenant);

        $item = ModerationItem::query()
            ->where('subject_type', ModerationSubject::Correction)
            ->find((string) $request->route('item'));
        abort_if($item === null, 404, 'No such correction in this municipality.');

        if (! $this->authority->hasDeclared($staff)) {
            throw ModerationRefused::needsDeclaration();
        }

        if ($this->authority->isRecusedFrom($item, $staff)) {
            throw ModerationRefused::recused();
        }

        // A sentence on a representative's page is published on the spot, with
        // no proposal step to put a second person behind it (D-002).
        if ($this->authority->isAffiliated($staff)) {
            throw ModerationRefused::noteNeedsAnotherAuthor();
        }

        return [$item, $staff, Correction::query()->findOrFail($item->subject_id)];
    }

    /** @param  array<string, mixed>  $changes */
    private function record(Correction $correction, StaffUser $staff, string $action, array $changes): void
    {
        $this->outbox->handle(self::NOTED, 'correction', $correction->id, []);

        $this->audit->tenant(
            actor: ActorType::Staff,
            action: $action,
            subjectType: 'correction',
            subjectId: $correction->id,
            changes: $changes,
            actorId: $staff->id,
        );
    }

    /** @param  callable(): void  $work */
    private function transaction(callable $work): void
    {
        DB::connection((string) config('tenancy.tenant_connection'))->transaction(fn () => $work());
    }

    private function answer(ModerationItem $item, StaffUser $staff): JsonResponse
    {
        return response()->json([
            'data' => ModerationItemResource::detail(
                $item,
                $this->authority->summary($item, $staff),
                $this->authority->availableDecisions($item, $staff),
            ),
        ])->header('Cache-Control', 'private, no-store');
    }
}
