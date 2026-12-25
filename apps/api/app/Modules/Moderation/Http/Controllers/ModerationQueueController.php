<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Controllers;

use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Moderation\Enums\ModerationQueue as Queue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Enums\VelocityAlertState;
use App\Modules\Moderation\Http\Resources\ModerationItemResource;
use App\Modules\Moderation\Http\Resources\VelocityAlertResource;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Moderation\Models\ReportVelocityAlert;
use App\Modules\Moderation\Queries\ModerationQueue;
use App\Modules\Moderation\Support\ModerationAuthority;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/staff/tenants/{tenant_key}/moderation/items
 * GET /api/v1/staff/tenants/{tenant_key}/moderation/items/{item}
 *
 * The queue and one item in it (`HW-E14-F01-T03`; FR-MOD-01, FR-MOD-05).
 *
 * READING THE QUEUE IS OPEN TO EVERY ROLE, deciding is not. A verifier or a
 * data editor looking at what is waiting is how a small team notices a
 * backlog, and the queue carries no citizen's identity for them to see. The
 * authority to act is asked for separately, by the decision endpoint, and the
 * review screen is told what this person may do rather than left to infer it
 * from their role — because the answer depends on the item as well (D-002).
 *
 * Both are `private, no-store`. These are unpublished reports: a shared
 * cache holding one is the same leak as publishing it.
 */
final class ModerationQueueController
{
    public function index(Request $request, ModerationQueue $queue): JsonResponse
    {
        $tenant = $this->tenant($request);

        $validated = $request->validate([
            'queue' => ['nullable', Rule::enum(Queue::class)],
            'subject_type' => ['nullable', Rule::enum(ModerationSubject::class)],
            'state' => ['nullable', 'array'],
            'state.*' => [Rule::enum(ModerationState::class)],
            'ward' => ['nullable', 'integer', 'min:1', 'max:99'],
            'assignment' => ['nullable', 'in:me,unassigned,any'],
            'restricted' => ['nullable', 'boolean'],
            'overdue' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $filters = $this->filters($request, $validated);
        $page = (int) ($validated['page'] ?? 1);
        $limit = ModerationQueue::PAGE_SIZE;

        $items = $queue->page($filters, $limit, ($page - 1) * $limit);

        // One extra pair of queries for the whole page, rather than one per row.
        $previews = $queue->previews($items);

        return $this->json([
            'data' => $items
                ->map(fn (ModerationItem $item): array => ModerationItemResource::row($item, $previews[$item->id] ?? null))
                ->values()
                ->all(),
            'meta' => [
                'tenant_key' => $tenant->tenant_key,
                'page' => $page,
                'per_page' => $limit,
                'total' => $queue->count($filters),
                /*
                 * The header numbers, counted over the municipality rather
                 * than the filtered page: "3 overdue" has to stay true when a
                 * moderator filters down to one ward, or the number stops
                 * being a reason to worry.
                 */
                'summary' => $queue->summary(['queue' => $filters['queue'] ?? null]),
                /*
                 * The open brigading alerts (HW-E14-F05-T01; docs/12 §16),
                 * here rather than behind an endpoint of their own so that
                 * the banner above the list and the list itself cannot
                 * disagree, and so a moderator opening the queue makes one
                 * request instead of two.
                 *
                 * Not filtered by the queue's filters. An alert about ward 4
                 * is still true while a moderator is looking at ward 9, and
                 * hiding it behind a filter is how the one thing on this
                 * screen that nobody asked for goes unseen.
                 */
                'velocity_alerts' => ReportVelocityAlert::query()
                    ->with('ward')
                    ->where('state', VelocityAlertState::Open->value)
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(fn (ReportVelocityAlert $alert): array => VelocityAlertResource::one($alert))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function show(Request $request, ModerationAuthority $authority): JsonResponse
    {
        $this->tenant($request);
        $staff = $this->staff($request);

        $item = $this->item($request);

        return $this->json([
            'data' => ModerationItemResource::detail(
                $item,
                $authority->summary($item, $staff),
                $authority->availableDecisions($item, $staff),
            ),
        ]);
    }

    /**
     * The filters, translated from what a URL can carry into what the query
     * speaks. A ward arrives as its NUMBER, because that is what a moderator
     * and the municipality's own URLs call it; its uuid is nobody's idea of an
     * address.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function filters(Request $request, array $validated): array
    {
        $states = array_map(
            static fn (mixed $state): ModerationState => ModerationState::from((string) $state),
            (array) ($validated['state'] ?? []),
        );

        $wardId = null;

        if (isset($validated['ward'])) {
            $wardId = TenantAdminUnit::query()
                ->wards()
                ->where('ward_number', (int) $validated['ward'])
                ->value('id');

            // A ward this municipality does not have filters to nothing,
            // rather than being ignored and quietly returning every ward.
            $wardId ??= '00000000-0000-0000-0000-000000000000';
        }

        $assignment = $validated['assignment'] ?? null;

        return [
            'queue' => isset($validated['queue']) ? Queue::from((string) $validated['queue']) : null,
            'subject_type' => isset($validated['subject_type'])
                ? ModerationSubject::from((string) $validated['subject_type'])
                : null,
            'states' => $states,
            'ward_id' => $wardId,
            'assigned_to' => $assignment === 'me' ? $this->staff($request)->id : null,
            'unassigned' => $assignment === 'unassigned',
            'restricted' => isset($validated['restricted']) ? $request->boolean('restricted') : null,
            'overdue' => $request->boolean('overdue'),
        ];
    }

    /*
     * Read by NAME, not taken as a positional argument. The route carries
     * {tenant_key} as well, and Laravel hands scalar route parameters to a
     * controller in the order the URL declares them — so a signature that
     * simply asked for a string would silently receive the tenant key. It
     * cost an afternoon once; it is worth four lines.
     */
    private function item(Request $request): ModerationItem
    {
        $item = ModerationItem::query()->find((string) $request->route('item'));

        abort_if($item === null, 404, 'No such item in this municipality.');

        return $item;
    }

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->attributes->get('tenant');

        // Only reachable if the route lost ResolveStaffTenant.
        abort_unless($tenant instanceof Tenant, 404);

        Gate::authorize('view', $tenant);

        return $tenant;
    }

    private function staff(Request $request): StaffUser
    {
        $staff = $request->user();

        abort_unless($staff instanceof StaffUser, 404);

        return $staff;
    }

    /** @param  array<string, mixed>  $payload */
    private function json(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
