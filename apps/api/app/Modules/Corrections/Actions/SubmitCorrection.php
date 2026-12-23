<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Corrections\Exceptions\CorrectionRefused;
use App\Modules\Corrections\Models\Correction;
use App\Modules\Corrections\Support\CorrectionRateLimits;
use App\Modules\Corrections\Support\CorrectionSubject;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Moderation\Actions\EnqueueModerationItem;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Accepts "there is a mistake on this page" into the municipality the page is
 * about (`HW-E15-F01-T01`; FR-COR-02, docs/05 §8.3).
 *
 * What makes this different from SubmitIssue, and why it is a separate
 * action rather than a flag on that one: a correction needs no account, no
 * verified address, no saved ward and no reporting scope, and it is not
 * stopped by the submission kill switch. Almost every check that makes
 * SubmitIssue long does not apply, and folding the two together would mean a
 * method whose first half is a list of conditions that are false for one of
 * its two callers.
 *
 * ONE TRANSACTION, in the tenant database, writes three things:
 *   the correction, pending;
 *   its moderation queue item, so a moderator can see it (FR-MOD-01);
 *   an audit event, in the municipality whose data it is about.
 *
 * No outbox event. Central does not index corrections: there is no "my
 * corrections" screen and nothing public is built from them, so an event
 * central would only file away is an event worth not writing. If a reader's
 * own list of corrections is ever wanted, this is where it starts.
 */
final class SubmitCorrection
{
    /** The audit action for an accepted correction. */
    public const AUDIT_SUBMITTED = 'correction.submitted';

    /** How many tracking codes to try before giving up (see newPublicId). */
    private const PUBLIC_ID_ATTEMPTS = 5;

    public function __construct(
        private readonly CorrectionRateLimits $limits,
        private readonly CorrectionSubject $subject,
        private readonly EnqueueModerationItem $enqueue,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array{
     *     page_url: string,
     *     message: string,
     *     suggested_source_url?: string|null,
     *     reporter_contact?: string|null,
     * }  $input
     * @param  string  $municipalityPath  "{province}/{district}/{localLevel}" from the route
     *
     * @throws CorrectionRefused
     */
    public function handle(
        Tenant $tenant,
        ?string $userId,
        array $input,
        string $fingerprint,
        string $municipalityPath,
    ): Correction {
        $this->limits->assertWithinLimits($userId, $fingerprint);

        $correction = DB::connection((string) config('tenancy.tenant_connection'))
            ->transaction(fn (): Correction => $this->write($tenant, $userId, $input, $fingerprint, $municipalityPath));

        // Spent only now: a correction that failed to write must not cost
        // somebody the hour they were going to use to send it again.
        $this->limits->record($userId, $fingerprint);

        return $correction;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function write(
        Tenant $tenant,
        ?string $userId,
        array $input,
        string $fingerprint,
        string $municipalityPath,
    ): Correction {
        [$subjectType, $subjectId] = $this->subject->resolve(
            $tenant,
            (string) $input['page_url'],
            $municipalityPath,
        );

        $correction = $this->createWithPublicId($tenant, fn (string $publicId): Correction => Correction::query()->create([
            'public_id' => $publicId,
            'page_url' => $input['page_url'],
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'message' => $input['message'],
            'suggested_source_url' => $input['suggested_source_url'] ?? null,
            'reporter_user_id' => $userId,
            /*
             * Only from somebody with no account (docs/05 §8.3). A signed-in
             * correction already has an address central can reach, and
             * keeping a second copy here would put a contact detail in a
             * municipality's database for nothing — so the controller's
             * field is ignored outright rather than trusted not to arrive.
             */
            'reporter_contact' => $userId === null ? ($input['reporter_contact'] ?? null) : null,
            'client_fingerprint' => $fingerprint,
            'state' => ModerationState::Pending,
        ]));

        /*
         * Into the corrections queue, in the same transaction. The ward is
         * passed when the page was a ward page, because a queue a moderator
         * filters by ward should show a correction about ward 4 under ward 4
         * — and left null otherwise rather than guessed, since a correction
         * about a municipality-wide page belongs to no ward.
         */
        $this->enqueue->handle(
            subject: ModerationSubject::Correction,
            subjectId: $correction->id,
            wardId: $subjectType === CorrectionSubject::WARD ? $subjectId : null,
        );

        /*
         * The trail names the correction and the page, and not the message:
         * the text is in `corrections`, and copying it into an append-only
         * table would outlive the row it came from (NFR-PRV-03). The contact
         * details never go near it at all.
         */
        $this->audit->tenant(
            actor: ActorType::Public,
            action: self::AUDIT_SUBMITTED,
            subjectType: 'correction',
            subjectId: $correction->id,
            changes: ['after' => [
                'public_id' => $correction->public_id,
                'page_url' => $correction->page_url,
                'subject_type' => $subjectType,
                'signed_in' => $userId !== null,
            ]],
            actorId: $userId,
        );

        return $correction;
    }

    /**
     * A tracking code, retried on the one-in-a-very-large-number collision.
     *
     * The same approach SubmitIssue takes, and for the same reason: fifty
     * random bits collide rarely enough that checking first would be a
     * wasted query on every submission and often enough, over years, that
     * not handling it at all would be a bug nobody could reproduce.
     *
     * @param  callable(string): Correction  $create
     */
    private function createWithPublicId(Tenant $tenant, callable $create): Correction
    {
        for ($attempt = 1; $attempt <= self::PUBLIC_ID_ATTEMPTS; $attempt++) {
            try {
                return $create(IssuePublicId::generate($tenant->tenant_key));
            } catch (QueryException $exception) {
                if ($attempt === self::PUBLIC_ID_ATTEMPTS || ! $this->isPublicIdCollision($exception)) {
                    throw $exception;
                }
            }
        }

        throw new LogicException('Unreachable: the loop above either returns or throws.');
    }

    private function isPublicIdCollision(QueryException $exception): bool
    {
        return $exception->getCode() === '23505'
            && str_contains($exception->getMessage(), 'corrections_public_id_unique');
    }
}
