<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Jobs;

use App\Modules\Accounts\Actions\IndexUserIssue;
use App\Modules\Corrections\Http\Controllers\CorrectionNoteController;
use App\Modules\Corrections\Jobs\TellCorrectionSender;
use App\Modules\Issues\Actions\RecordLifecycleChange;
use App\Modules\Issues\Actions\SubmitIssue;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Actions\RecordModerationDecision;
use App\Modules\Publishing\Actions\IndexPersonPage;
use App\Modules\Publishing\Models\ProcessedOutboxEvent;
use App\Modules\Publishing\Support\CacheTags;
use App\Modules\Publishing\Support\TenantPath;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use App\Modules\Tenancy\Models\OutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Drains one municipality's outbox into the central indexes (docs/12 §4.3).
 *
 * For each pending event, applying it and recording it as processed share one
 * CENTRAL transaction; only then is the tenant row stamped. A crash after the
 * central commit leaves the tenant row pending, and the next run finds the
 * event in processed_outbox_events and only stamps it. Nothing is applied
 * twice and nothing is lost.
 *
 * Unique per tenant, so a burst of dispatches — one per import, one per
 * minute from the scheduler — cannot run two drains of the same outbox at once.
 */
final class DispatchTenantOutbox implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const BATCH = 500;

    public function __construct(public readonly string $tenantId) {}

    public function uniqueId(): string
    {
        return $this->tenantId;
    }

    public function handle(TenantManager $tenancy, IndexPersonPage $indexPersonPage, IndexUserIssue $indexUserIssue): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null) {
            return;
        }

        $applied = 0;

        $tenancy->run($tenant, function () use ($indexPersonPage, $indexUserIssue, &$applied): void {
            $central = DB::connection((string) config('tenancy.central_connection'));

            foreach (OutboxEvent::query()->pending()->limit(self::BATCH)->get() as $event) {
                $wasApplied = $central->transaction(function () use ($event, $indexPersonPage, $indexUserIssue): bool {
                    if (ProcessedOutboxEvent::query()->whereKey($event->id)->exists()) {
                        return true;
                    }

                    if (! $this->apply($event, $indexPersonPage, $indexUserIssue)) {
                        return false;
                    }

                    ProcessedOutboxEvent::query()->create([
                        'event_id' => $event->id,
                        'tenant_id' => $this->tenantId,
                        'event_type' => $event->event_type,
                    ]);

                    return true;
                });

                if ($wasApplied) {
                    $event->forceFill(['processed_at' => now()])->save();
                    $applied++;
                }
            }
        }, allowInactive: true);

        // Holdings changed outside an import — through RecordOfficeHolding or
        // EndOfficeHolding — reach the web tier this way, and so does a report
        // being approved or its timeline moving. After an import this repeats
        // the import's own signal, which is harmless.
        //
        // This is also why an event must be APPLIED rather than merely
        // understood: until HW-E30-F03-T01, `issue.lifecycle.changed` had no
        // case here at all, so it stayed pending, logged a warning on every
        // run, and never counted towards this signal — a report marked
        // resolved left its ward page saying otherwise until something else
        // happened to drain.
        $path = TenantPath::of($tenant);

        if ($applied > 0 && $path !== null) {
            DispatchRevalidation::dispatch([CacheTags::place($path), CacheTags::INDEX]);
        }
    }

    /**
     * An event type this code does not know stays pending rather than being
     * marked done: it was written by newer code, and newer code will apply it.
     */
    private function apply(OutboxEvent $event, IndexPersonPage $indexPersonPage, IndexUserIssue $indexUserIssue): bool
    {
        /*
         * A settled correction: its sender is told, by a job of its own. The
         * job reads the state when it runs, so an event for a correction that
         * has since been reopened tells nobody anything.
         */
        if ($event->event_type === RecordModerationDecision::DECIDED && $event->subject_type === 'correction') {
            TellCorrectionSender::dispatch($this->tenantId, $event->subject_id);

            return true;
        }

        // Nothing to index. Applying it is what refreshes the page's cache.
        if ($event->event_type === CorrectionNoteController::NOTED) {
            return true;
        }

        /*
         * Everything that moves a report: it was filed (HW-E11-F01-T02), a
         * moderator settled it (HW-E14-F01-T01), or its public timeline moved
         * (HW-E14-F01-T03). All three change what the reporter's own "My
         * reports" screen should say, and all three are applied the same way:
         * read the tenant row now and bring central's copy into step with it
         * (HW-E30-F03-T01).
         *
         * Reading the row rather than trusting the payload is deliberate.
         * Events can be applied out of order after a retry, and a payload
         * describes the moment it was written; the row describes now. An
         * upsert from the row therefore converges however the events arrive.
         *
         * `moderation.decided` is recorded against the SUBJECT, which for a
         * report is the issue — docs/05 §9.1 — so the three share a subject
         * type and only differ in which of them wrote the event.
         */
        if (in_array($event->event_type, [
            SubmitIssue::SUBMITTED,
            RecordModerationDecision::DECIDED,
            RecordLifecycleChange::CHANGED,
        ], true)) {
            return $this->indexIssue($event, $indexUserIssue);
        }

        if ($event->event_type === RecordOutboxEvent::HOLDING_CHANGED) {
            $personId = $event->payload['person_id'] ?? null;

            // Malformed, and retrying cannot fix it: a nightly rebuild covers
            // whichever page it was about.
            if (is_string($personId) && $personId !== '') {
                $indexPersonPage->handle($personId);
            }

            return true;
        }

        Log::warning('Outbox event of an unknown type left pending', [
            'tenant_id' => $this->tenantId,
            'event_id' => $event->id,
            'event_type' => $event->event_type,
        ]);

        return false;
    }

    /**
     * Brings central's copy of the report this event is about into step.
     *
     * A `moderation.decided` event about something other than a report — a
     * person page, say, once more subjects reach the queue — carries a subject
     * id that is not an issue, so the lookup finds nothing and the event is
     * still marked done: there is simply no report index entry to keep.
     */
    private function indexIssue(OutboxEvent $event, IndexUserIssue $indexUserIssue): bool
    {
        if ($event->subject_type !== 'issue') {
            return true;
        }

        $issue = Issue::query()->whereKey($event->subject_id)->first();

        /*
         * The report is gone from the municipality that held it. Retrying
         * cannot bring it back, so the event is done — but central must not go
         * on listing it, which is what the delete is for.
         */
        if (! $issue instanceof Issue) {
            $indexUserIssue->forget($this->tenantId, $event->subject_id);

            return true;
        }

        $indexUserIssue->handle($this->tenantId, $issue);

        return true;
    }
}
