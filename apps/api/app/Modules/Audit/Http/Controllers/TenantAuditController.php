<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Controllers;

use App\Modules\Audit\Enums\ActorType;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/staff/tenants/{tenant_key}/audit
 *
 * A municipality's own audit trail (`HW-E14-F01-T03`; FR-AUD-01, FR-AUD-03).
 *
 * READABLE BY EVERY ROLE IN THE MUNICIPALITY, not only by an operator admin.
 * That is the point of keeping it: a trail only its keeper can read is not
 * accountability, it is a filing cabinet. A verifier should be able to see who
 * approved the report they are looking at, and a volunteer should be able to
 * see what was done to their own work.
 *
 * Newest first, because the question is almost always "what just happened".
 * Paged by a cursor on the id rather than by an offset: this table only grows,
 * entries are appended while somebody reads it, and page 2 of an offset-paged
 * list would silently repeat a row for every event written in between.
 *
 * `changes` is returned as it was recorded. Everything written to this table
 * is already redaction-aware at the point of writing — an encrypted field
 * appears as "[redacted]" and a moderator's note as `has_note: true`
 * (docs/05 §9.1) — so there is nothing to filter here, and filtering would
 * only hide the day somebody writes a value they should not have.
 */
final class TenantAuditController
{
    public const PAGE_SIZE = 50;

    public function __invoke(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        abort_unless($tenant instanceof Tenant, 404);

        Gate::authorize('view', $tenant);

        $validated = $request->validate([
            'action' => ['nullable', 'string', 'max:60'],
            'subject_type' => ['nullable', 'string', 'max:30'],
            'subject_id' => ['nullable', 'uuid'],
            'actor_type' => ['nullable', Rule::enum(ActorType::class)],
            'actor_id' => ['nullable', 'uuid'],
            'before' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = TenantAuditEvent::query()->orderByDesc('id')->limit(self::PAGE_SIZE + 1);

        foreach (['action', 'subject_type', 'subject_id', 'actor_id'] as $exact) {
            if (isset($validated[$exact])) {
                $query->where($exact, $validated[$exact]);
            }
        }

        if (isset($validated['actor_type'])) {
            $query->where('actor_type', (string) $validated['actor_type']);
        }

        if (isset($validated['before'])) {
            $query->where('id', '<', (int) $validated['before']);
        }

        $events = $query->get();

        // One more than the page was asked for: if it came back, there is
        // another page, and the client is told so rather than having to
        // discover it by asking for an empty one.
        $hasMore = $events->count() > self::PAGE_SIZE;
        $events = $events->take(self::PAGE_SIZE);

        return response()->json([
            'data' => $events->map(fn (TenantAuditEvent $event): array => [
                'id' => $event->id,
                'actor_type' => $event->actor_type->value,
                'actor_id' => $event->getAttribute('actor_id'),
                'action' => $event->action,
                'subject_type' => $event->subject_type,
                'subject_id' => $event->subject_id,
                'changes' => $event->changes,
                'request_id' => $event->request_id,
                'occurred_at' => $event->getAttribute('occurred_at')?->toIso8601String(),
            ])->values()->all(),
            'meta' => [
                'tenant_key' => $tenant->tenant_key,
                'per_page' => self::PAGE_SIZE,
                'has_more' => $hasMore,
                // The cursor for the next page: the oldest id on this one.
                'next_before' => $hasMore ? $events->last()?->id : null,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
