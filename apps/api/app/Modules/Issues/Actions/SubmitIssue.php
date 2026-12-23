<?php

declare(strict_types=1);

namespace App\Modules\Issues\Actions;

use App\Modules\Accounts\Models\User;
use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Enums\IssueLanguage;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\LocationPrecision;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Issues\Exceptions\SubmissionRefused;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Issues\Settings\IssueSettings;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Issues\Support\IssueRateLimits;
use App\Modules\Issues\Support\ReporterRelationshipSnapshot;
use App\Modules\Issues\Support\ReportingScopeDecision;
use App\Modules\Issues\Support\ReportingScopeGate;
use App\Modules\Media\Actions\AttachMedia;
use App\Modules\Media\Exceptions\UploadRefused;
use App\Modules\Moderation\Actions\EnqueueModerationItem;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Publishing\Jobs\DispatchTenantOutbox;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Accepts a citizen's report into the municipality it is about
 * (`HW-E11-F01-T02`; FR-ISS-01, FR-ISS-03, FR-ISS-04, FR-ISS-06, FR-ISS-10).
 *
 * The caller has already resolved the tenant from the URL and authenticated
 * the session; everything else that decides whether a report may exist is
 * here, in one place, so that a second entry point — a staff screen entering
 * a report taken over the counter, for instance — cannot accidentally skip
 * half of it.
 *
 * The order of the checks is deliberate and is the order of their cost to the
 * person: the kill switch and the account's own state are free and refuse
 * before anything is read; the ward lookup is next; the reporting scope after
 * that, because it is the last refusal a citizen can do something about; the
 * limits last, because a limit refusal spends the citizen's patience on a
 * report they had already written, and refusing it earlier for a reason that
 * was true all along would be worse.
 *
 * ONE TRANSACTION, in the tenant database, writes five things:
 *   the report, pending;
 *   its first timeline entry, so the public timeline starts at the beginning;
 *   its moderation queue item, so a moderator can see it (HW-E14-F01-T01);
 *   an outbox event, so central hears about it exactly once (docs/12 §4.3);
 *   an audit event, in the municipality whose data changed.
 * A report with no timeline, no queue item, or no outbox event would all be
 * silent failures — none shows up as an error, and each is only noticed much
 * later by someone wondering where a report went.
 */
final class SubmitIssue
{
    /** Written to the tenant outbox when a report is accepted. */
    public const SUBMITTED = 'issue.submitted';

    /** The audit action for an accepted report. */
    public const AUDIT_SUBMITTED = 'issue.submitted';

    /** How many public ids to try before giving up (see newPublicId). */
    private const PUBLIC_ID_ATTEMPTS = 5;

    public function __construct(
        private readonly IssueSettings $settings,
        private readonly IssueRateLimits $limits,
        private readonly ReporterRelationshipSnapshot $relationship,
        private readonly ReportingScopeGate $scope,
        private readonly AttachMedia $attachMedia,
        private readonly EnqueueModerationItem $enqueue,
        private readonly RecordOutboxEvent $outbox,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array{
     *     category_key: string,
     *     title: string,
     *     description: string,
     *     language: IssueLanguage,
     *     latitude?: float|null,
     *     longitude?: float|null,
     *     location_public_precision?: LocationPrecision,
     *     location_text?: string|null,
     *     media_ids?: list<string>,
     * }  $input
     *
     * @throws SubmissionRefused
     * @throws UploadRefused
     */
    public function handle(
        Tenant $tenant,
        User $user,
        TenantAdminUnit $ward,
        array $input,
        string $fingerprint,
    ): Issue {
        if ($this->settings->submissionsPaused()) {
            throw SubmissionRefused::paused();
        }

        if (! $user->status->canSignIn()) {
            throw SubmissionRefused::accountNotActive();
        }

        if (! $user->hasVerifiedEmail()) {
            throw SubmissionRefused::emailNotVerified();
        }

        $this->assertWithinReportingScope($user, $ward->id);

        $this->limits->assertWithinLimits($user, $ward->id, $fingerprint);

        $relationship = $this->relationship->for($user, $tenant, $ward);

        $issue = DB::connection((string) config('tenancy.tenant_connection'))
            ->transaction(fn (): Issue => $this->write($tenant, $user, $ward, $input, $fingerprint, $relationship));

        /*
         * The limits are spent only now. A report refused by a limit does not
         * spend one, and neither does one that failed to write — an insert
         * that rolled back must not cost the citizen an hour.
         */
        $this->limits->record($user, $fingerprint);

        /*
         * Drain this municipality's outbox now, after the commit and never
         * before (the importer does the same, for the same reason: a drain
         * queued inside the transaction could run before the events it is
         * meant to read exist).
         *
         * Why not leave it to the scheduler, which runs every minute anyway:
         * the receipt this submission produces offers "See my reports"
         * (docs/09 §5.5), and that list is built from the central index the
         * drain writes. Waiting for the next tick would mean a citizen taps
         * the button the product just gave them and does not find the report
         * they just filed. The job is unique per municipality, so a burst of
         * reports queues one drain, not one each.
         */
        DispatchTenantOutbox::dispatch($tenant->id);

        return $issue;
    }

    /**
     * The municipality's reporting scope (FR-ACC-09, D-012, docs/12 §12.4).
     *
     * Checked HERE rather than in the controller, with the other reasons a
     * report may not exist, so that a second entry point cannot skip it — and
     * read from the municipality's own settings rather than from anything
     * central has cached, because this is the answer that decides.
     *
     * A scope change never touches reports already filed (§12.4 rule 4):
     * nothing in this method reads or writes an existing report, and
     * narrowing the scope narrows only what may be added from now on.
     *
     * @throws SubmissionRefused
     */
    private function assertWithinReportingScope(User $user, string $wardId): void
    {
        $decision = $this->scope->decide(
            $user,
            $wardId,
            $this->settings->reportingScope(),
            $this->settings->savedWardCooldownHours(),
        );

        if ($decision->allowed) {
            return;
        }

        $availableFrom = $decision->availableFrom?->toIso8601String();

        /*
         * The two sentences differ in what they ask of the citizen: save the
         * ward, or wait. The date is in the body as well as in the sentence,
         * so a screen can render it in the reader's own language rather than
         * parsing an English one back out of prose.
         */
        throw SubmissionRefused::reportingScopeRestricted(
            reason: (string) $decision->reason,
            availableFrom: $availableFrom,
            detail: $decision->reason === ReportingScopeDecision::NOT_SAVED
                ? 'This municipality accepts reports only about wards saved to your account. Add this ward to My wards and try again.'
                : "This ward was added to your account too recently. Reports about it can be sent from {$availableFrom}.",
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function write(
        Tenant $tenant,
        User $user,
        TenantAdminUnit $ward,
        array $input,
        string $fingerprint,
        ReporterRelationship $relationship,
    ): Issue {
        $precision = $input['location_public_precision'] ?? LocationPrecision::Approximate;
        $latitude = $input['latitude'] ?? null;
        $longitude = $input['longitude'] ?? null;

        $issue = $this->createWithPublicId($tenant, fn (string $publicId): Issue => Issue::query()->create([
            'public_id' => $publicId,
            'ward_id' => $ward->id,
            'category_key' => $input['category_key'],
            'title' => $input['title'],
            'description' => $input['description'],
            'language' => $input['language'],
            'location_public_precision' => $precision,
            'location_text' => $input['location_text'] ?? null,
            'moderation_state' => ModerationState::Pending,
            'lifecycle_status' => LifecycleStatus::Open,
            'reporter_user_id' => $user->id,
            'reporter_relationship' => $relationship,
            'client_fingerprint' => $fingerprint,
            'submitted_at' => now(),
        ]));

        /*
         * The point goes in with explicit SQL. The model does not map the
         * geography column at all, on purpose: a mapped attribute is one
         * toArray() away from putting a reporter's exact position in a
         * response (FR-ISS-09), and the stored point IS exact whatever
         * precision the citizen chose for showing it.
         */
        if ($latitude !== null && $longitude !== null) {
            DB::connection((string) config('tenancy.tenant_connection'))
                ->update(
                    'UPDATE issues SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?',
                    [$longitude, $latitude, $issue->id],
                );
        }

        /*
         * The photographs, claimed for this report (HW-E12-F01-T03). Inside
         * the transaction, because a report that quietly lost the photograph
         * the citizen chose is a report they will not recognise — and an
         * attachment refused after the insert would leave the report filed
         * and the picture orphaned.
         *
         * They stay private. Nothing published them here; approval does
         * (FR-MED-03).
         */
        $this->attachMedia->handle($issue->id, $user->id, $input['media_ids'] ?? []);

        /*
         * The first timeline entry (FR-ISS-08). from_status null to `open` is
         * "this was reported": the timeline a reader sees should begin where
         * the report did, not at whatever a moderator does first.
         */
        IssueStatusEvent::query()->create([
            'issue_id' => $issue->id,
            'from_status' => null,
            'to_status' => LifecycleStatus::Open,
        ]);

        /*
         * Into the queue, in the same transaction (FR-MOD-01). The report's
         * own `moderation_state` already says `pending`, but no moderator
         * reads that: they read a queue, with a ward, a due date and an
         * assignee. A report whose state said pending while no item existed
         * would be invisible to every moderator and perfectly fine in the
         * database — the one failure shape nobody notices until a citizen
         * asks what happened to their report.
         */
        $this->enqueue->handle(
            subject: ModerationSubject::Issue,
            subjectId: $issue->id,
            wardId: $ward->id,
        );

        $this->outbox->handle(self::SUBMITTED, 'issue', $issue->id, [
            'ward_id' => $ward->id,
            'public_id' => $issue->public_id,
            'reporter_user_id' => $user->id,
        ]);

        /*
         * The audit event names the report and the account, because the trail
         * is read by moderators and by whoever answers a complaint about a
         * report. It does NOT carry the title or the description: the content
         * is in `issues`, and copying it into an append-only table would
         * survive the deletion of the report it came from (NFR-PRV-03).
         */
        $this->audit->tenant(
            actor: ActorType::Public,
            action: self::AUDIT_SUBMITTED,
            subjectType: 'issue',
            subjectId: $issue->id,
            changes: [
                'public_id' => $issue->public_id,
                'ward_id' => $ward->id,
                'category_key' => $input['category_key'],
                'reporter_relationship' => $relationship->value,
            ],
            actorId: $user->id,
        );

        return $issue;
    }

    /**
     * Creates the report, retrying on a public id collision.
     *
     * Ten Crockford base32 characters are 50 random bits, so a collision is
     * not something to plan a user journey around — but the column is unique,
     * and the one thing that must not happen is a citizen losing a written
     * report to a 500 because two random strings matched. The retry is the
     * cheap half of "collision-safe"; the unique index is the half that is
     * actually true.
     *
     * The insert is the caller's, taking the id to use, so that the written
     * attributes stay a literal list at the call site where static analysis
     * can still check every key against the model.
     *
     * @param  callable(string): Issue  $insert
     */
    private function createWithPublicId(Tenant $tenant, callable $insert): Issue
    {
        for ($attempt = 1; $attempt <= self::PUBLIC_ID_ATTEMPTS; $attempt++) {
            $publicId = IssuePublicId::generate($tenant->tenant_key);

            try {
                /*
                 * A savepoint per attempt. Inside the outer transaction a
                 * failed insert aborts the whole PostgreSQL transaction, so
                 * without this the retry would run against a transaction that
                 * refuses every further statement.
                 */
                return DB::connection((string) config('tenancy.tenant_connection'))
                    ->transaction(fn (): Issue => $insert($publicId));
            } catch (QueryException $exception) {
                if (! $this->isPublicIdCollision($exception) || $attempt === self::PUBLIC_ID_ATTEMPTS) {
                    throw $exception;
                }
            }
        }

        // Unreachable: the loop either returns or rethrows on its last pass.
        throw new LogicException('Could not allocate an issue public id.');
    }

    private function isPublicIdCollision(QueryException $exception): bool
    {
        return $exception->getCode() === '23505'
            && str_contains($exception->getMessage(), 'issues_public_id_unique');
    }
}
