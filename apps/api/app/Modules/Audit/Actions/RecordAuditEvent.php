<?php

declare(strict_types=1);

namespace App\Modules\Audit\Actions;

use App\Modules\Audit\Enums\ActorType;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Audit\Models\BaseAuditEvent;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Audit\Support\RequestId;

/**
 * Appends an event to the audit trail of the database the change was made in
 * (docs/05 §9.1).
 *
 * The caller says which database, because the caller knows: a change to a
 * person is central, a change to an office holding belongs to the tenant
 * whose database it was written to. Guessing from the subject type would put
 * a tenant's history in central the first time a new subject type appeared.
 *
 * Writing inside the caller's transaction is the point. An event for a change
 * that was rolled back is a false record; a change committed without its
 * event is an unaudited one. Sharing the transaction rules out both.
 */
final class RecordAuditEvent
{
    public function __construct(private readonly RequestId $requestId) {}

    /**
     * @param  array<string, mixed>|null  $changes  {"before": {...}, "after": {...}}, or a summary for run-level events
     */
    public function central(
        ActorType $actor,
        string $action,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?array $changes = null,
        ?string $requestId = null,
        ?string $actorId = null,
    ): AuditEvent {
        /** @var AuditEvent */
        return $this->write(new AuditEvent, $actor, $action, $subjectType, $subjectId, $changes, $requestId, $actorId);
    }

    /**
     * @param  array<string, mixed>|null  $changes
     */
    public function tenant(
        ActorType $actor,
        string $action,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?array $changes = null,
        ?string $requestId = null,
        ?string $actorId = null,
    ): TenantAuditEvent {
        /** @var TenantAuditEvent */
        return $this->write(new TenantAuditEvent, $actor, $action, $subjectType, $subjectId, $changes, $requestId, $actorId);
    }

    /**
     * @param  array<string, mixed>|null  $changes
     */
    private function write(
        BaseAuditEvent $event,
        ActorType $actor,
        string $action,
        ?string $subjectType,
        ?string $subjectId,
        ?array $changes,
        ?string $requestId,
        ?string $actorId,
    ): BaseAuditEvent {
        /*
         * The caller's id wins where it has one — an import run passes its
         * own run id, which is the thing worth correlating those rows by —
         * and otherwise the request being served supplies it. Defaulting
         * here rather than asking every caller is what makes the column
         * actually populated: before the v0.2 security review two writes in
         * the whole application passed one, and §19.2 had been promising
         * request ids on the audit trail since v0.1.
         *
         * Still null in a queued job or a console command, where there is no
         * request. See RequestId for why that is the right answer and not a
         * gap.
         */
        $event->forceFill([
            'actor_type' => $actor->value,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'changes' => $changes,
            'request_id' => $requestId ?? $this->requestId->get(),
        ])->save();

        return $event;
    }
}
