<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Controllers;

use App\Modules\Moderation\Actions\AnswerVelocityAlert;
use App\Modules\Moderation\Enums\VelocityAlertState;
use App\Modules\Moderation\Http\Resources\VelocityAlertResource;
use App\Modules\Moderation\Models\ReportVelocityAlert;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * PUT /api/v1/staff/tenants/{tenant_key}/moderation/alerts/{alert}
 *
 * Answering a velocity alert (`HW-E14-F05-T01`; FR-MOD-06, docs/12 §16).
 *
 * **Reading** the alerts needs no endpoint of its own: the open ones come
 * back in the queue's own `meta`, so the banner above the list and the list
 * itself can never disagree about what is happening in a ward, and a
 * moderator opening the queue makes one request rather than two.
 *
 * Answering is open to every role that may read the queue, which is every
 * role in the municipality. The reasoning is the queue's own
 * (ModerationQueueController): a verifier noticing that ward 4 has taken
 * eleven reports in six hours and saying so is the thing this alert exists
 * for, and nothing is published or refused by answering it. The decisions
 * that do need moderation authority are the reports', and they are asked for
 * separately, one report at a time.
 */
final class VelocityAlertController
{
    public function update(Request $request, AnswerVelocityAlert $answer): JsonResponse
    {
        $this->tenant($request);
        $staff = $this->staff($request);

        $validated = $request->validate([
            'state' => ['required', Rule::in([
                VelocityAlertState::Acknowledged->value,
                VelocityAlertState::Dismissed->value,
            ])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $alert = ReportVelocityAlert::query()->find((string) $request->route('alert'));

        abort_if($alert === null, 404, 'No such alert in this municipality.');

        $answered = $answer->handle(
            $alert,
            $staff,
            VelocityAlertState::from((string) $validated['state']),
            $validated['note'] ?? null,
        );

        return response()
            ->json(['data' => VelocityAlertResource::one($answered)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->attributes->get('tenant');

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
}
