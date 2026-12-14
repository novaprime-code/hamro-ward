<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Issues\Actions\RecordLifecycleChange;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/staff/tenants/{tenant_key}/issues/{public_id}/status
 *
 * Moves a published report along its timeline (`HW-E14-F01-T03`, FR-ISS-08).
 *
 * Addressed by PUBLIC ID, not by the row's uuid, because that is the code on
 * the citizen's receipt and the one a moderator has in front of them when
 * somebody rings up about a report. The uuid is an implementation detail that
 * appears in no human conversation.
 *
 * `moderate` is the authority: deciding what the municipality says it has done
 * about a problem is the same kind of public statement as deciding whether the
 * problem is shown at all.
 */
final class StaffIssueLifecycleController
{
    public function __invoke(Request $request, RecordLifecycleChange $record): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless($tenant instanceof Tenant, 404);

        $staff = $request->user();
        abort_unless($staff instanceof StaffUser, 404);

        Gate::authorize('moderate', $tenant);

        /*
         * Normalised before it is looked up, exactly as on the public path: a
         * moderator reads the code off a phone call or a screenshot, and
         * Crockford's look-alikes (I and L for 1, O for 0) are what a person
         * gets wrong. A code that cannot be one is a 404 before any query.
         *
         * Read by NAME: {tenant_key} precedes it in the URL, and a positional
         * string parameter would be handed the tenant key instead.
         */
        $normalised = IssuePublicId::normalise((string) $request->route('public_id'));

        $issue = $normalised === null ? null : Issue::query()->where('public_id', $normalised)->first();

        abort_if($issue === null, 404, 'No report with that code in this municipality.');

        $validated = $request->validate([
            'status' => ['required', Rule::enum(LifecycleStatus::class)],
            // Published beside the step, so both languages are offered and
            // neither is required: a municipality that only writes Nepali
            // should not be pushed into machine English.
            'note_ne' => ['nullable', 'string', 'max:500'],
            'note_en' => ['nullable', 'string', 'max:500'],
        ]);

        $event = $record->handle(
            issue: $issue,
            actor: $staff,
            to: LifecycleStatus::from((string) $validated['status']),
            noteNe: $validated['note_ne'] ?? null,
            noteEn: $validated['note_en'] ?? null,
        );

        return response()->json([
            'data' => [
                'public_id' => $issue->public_id,
                'lifecycle_status' => $issue->refresh()->lifecycle_status->value,
                'timeline' => $issue->statusEvents()->get()
                    ->map(fn (IssueStatusEvent $step): array => [
                        'from_status' => $step->from_status?->value,
                        'to_status' => $step->to_status->value,
                        'note' => ['ne' => $step->note_ne, 'en' => $step->note_en],
                        'created_at' => $step->created_at->toIso8601String(),
                    ])->values()->all(),
                'recorded' => [
                    'id' => $event->id,
                    'to_status' => $event->to_status->value,
                ],
            ],
        ], 201)->header('Cache-Control', 'private, no-store');
    }
}
