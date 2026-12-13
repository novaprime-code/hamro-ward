<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Actions\EnqueueModerationItem;
use App\Modules\Moderation\Actions\RecordModerationDecision;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\ModerationQueue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Enums\RejectionReason;
use App\Modules\Moderation\Exceptions\ModerationRefused;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Offices\Models\OfficeHolding;
use App\Modules\Staff\Actions\AddRecusal;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Enums\RecusalScope;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\OutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/*
| The moderation state machine (HW-E14-F01-T01; FR-MOD-02..06, D-002).
|
| Every test here runs inside a live municipality, because the item and the
| report it is about live in the tenant database while the moderator, their
| declaration and their recusals live in central — and the rules are exactly
| the ones that span that boundary. A test that faked either half would prove
| nothing about the thing that is hard.
*/

/**
 * A report in the queue, with the item the submission created for it.
 *
 * @return array{0: Issue, 1: ModerationItem}
 */
function queuedReport(Tenant $tenant, string $path, int $ward = 1): array
{
    $user = User::factory()->create();

    sendReport($user, $path, $ward)->assertCreated();

    return inTenant($tenant, function (): array {
        $issue = Issue::query()->firstOrFail();
        $item = ModerationItem::query()->firstOrFail();

        return [$issue, $item];
    });
}

/** A moderator who has declared no affiliation: the simple case. */
function unaffiliatedModerator(): StaffUser
{
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();
    app(DeclareAffiliation::class)->handle($staff, hasAffiliation: false);

    return $staff;
}

/** A moderator who has declared a party. */
function affiliatedModerator(string $partyId = 'aaaaaaaa-0000-4000-8000-000000000001'): StaffUser
{
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();
    app(DeclareAffiliation::class)->handle($staff, hasAffiliation: true, details: ['party_id' => $partyId]);

    return $staff;
}

function decide(
    ModerationItem $item,
    StaffUser $actor,
    ModerationDecisionType $decision,
    ?ModerationDecisionType $proposes = null,
    ?RejectionReason $reason = null,
    ?string $note = null,
): ModerationDecision {
    return app(RecordModerationDecision::class)->handle($item, $actor, $decision, $proposes, $reason, $note);
}

it('queues a report as it is submitted, in the same transaction', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);

        inTenant($tenant, function () use ($issue, $item): void {
            expect($item->subject_type)->toBe(ModerationSubject::Issue)
                ->and($item->subject_id)->toBe($issue->id)
                ->and($item->queue)->toBe(ModerationQueue::Issues)
                ->and($item->state)->toBe(ModerationState::Pending)
                ->and($item->is_restricted)->toBeFalse()
                ->and($item->ward_id)->toBe($issue->ward_id)
                ->and($item->assigned_to)->toBeNull()
                ->and($item->isOpen())->toBeTrue()
                ->and($item->isOverdue())->toBeFalse()
                ->and($item->decisions()->count())->toBe(0);

            // FR-MOD-05: the queue can say how long this has against its target.
            expect($item->due_at)->not->toBeNull()
                ->and($item->due_at->diffInHours(now(), absolute: true))->toBeLessThanOrEqual(24);
        });
    });
});

it('publishes a report when an unaffiliated moderator approves it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator, $issue): void {
            decide($item, $moderator, ModerationDecisionType::Approve);

            // Both halves, and they agree: the item mirrors, the report is truth.
            expect($item->refresh()->state)->toBe(ModerationState::Approved)
                ->and($issue->refresh()->moderation_state)->toBe(ModerationState::Approved)
                ->and($issue->published_at)->not->toBeNull();
        });
    });
});

it('does not move published_at when an approved report is approved again', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator, $issue): void {
            decide($item, $moderator, ModerationDecisionType::Approve);
            $firstPublished = $issue->refresh()->published_at;

            $this->travel(2)->days();

            decide($item, $moderator, ModerationDecisionType::NeedsReview);
            decide($item, $moderator, ModerationDecisionType::Approve);

            expect($issue->refresh()->published_at->timestamp)->toBe($firstPublished->timestamp);
        });
    });
});

it('records who decided, what and why, and leaves it there', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator): void {
            $decision = decide(
                $item,
                $moderator,
                ModerationDecisionType::Reject,
                reason: RejectionReason::AccusesNamedPerson,
                note: 'Names the ward secretary.',
            );

            expect($decision->decision)->toBe(ModerationDecisionType::Reject)
                ->and($decision->reason_code)->toBe(RejectionReason::AccusesNamedPerson)
                ->and($decision->note)->toBe('Names the ward secretary.')
                ->and($decision->actor_staff_id)->toBe($moderator->id);

            // FR-MOD-02 is only worth anything if the record cannot be tidied up.
            expectRejectedByTenantDatabase(fn () => $decision->newQuery()
                ->whereKey($decision->id)
                ->update(['note' => 'Something else']));

            expectRejectedByTenantDatabase(fn () => $decision->newQuery()->whereKey($decision->id)->delete());
        });
    });
});

it('refuses a refusal with no reason, and a reason on something that is not one', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator): void {
            expect(fn () => decide($item, $moderator, ModerationDecisionType::Reject))
                ->toThrow(ModerationRefused::class);

            expect(fn () => decide($item, $moderator, ModerationDecisionType::Approve, reason: RejectionReason::Spam))
                ->toThrow(ModerationRefused::class);

            // "other" is the escape hatch, and it is only honest if explained.
            expect(fn () => decide($item, $moderator, ModerationDecisionType::Reject, reason: RejectionReason::Other))
                ->toThrow(ModerationRefused::class);

            $decision = decide(
                $item,
                $moderator,
                ModerationDecisionType::Reject,
                reason: RejectionReason::Other,
                note: 'Duplicate of a report in the next ward, which is not quite "duplicate".',
            );

            expect($decision->reason_code)->toBe(RejectionReason::Other);
        });
    });
});

it('will not let an undeclared account moderate at all', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $undeclared = StaffUser::factory()->twoFactorConfirmed()->create();

        inTenant($tenant, function () use ($item, $undeclared): void {
            $refusal = null;

            try {
                decide($item, $undeclared, ModerationDecisionType::Approve);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            expect($refusal?->type())->toBe('affiliation-not-declared');
        });
    });
});

it('refuses a moderator recused from the ward the report is in', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        app(AddRecusal::class)->handle(
            actor: $moderator,
            staff: $moderator,
            scope: RecusalScope::AdminUnit,
            scopeId: $issue->ward_id,
            reason: 'I live there and my sister chairs the ward committee.',
        );

        inTenant($tenant, function () use ($item, $moderator): void {
            $refusal = null;

            try {
                decide($item, $moderator, ModerationDecisionType::Approve);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            expect($refusal?->type())->toBe('moderator-recused');
        });
    });
});

it('refuses a moderator recused from a party that holds a seat in that ward', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();
        $partyId = (string) Str::uuid();

        /*
         * A report names nobody — reports are about problems, not people
         * (docs/03 §2) — so the conflict has to be found through the ward's
         * current seats. This is the join RecusalSubjects exists for.
         */
        inTenant($tenant, function () use ($issue, $partyId): void {
            OfficeHolding::query()->create([
                'person_id' => (string) Str::uuid(),
                'position_key' => 'ward_chair',
                'constituency_id' => $issue->ward_id,
                'seat_index' => 1,
                'party_id' => $partyId,
                'start_date' => now()->subYear()->toDateString(),
            ]);
        });

        app(AddRecusal::class)->handle(
            actor: $moderator,
            staff: $moderator,
            scope: RecusalScope::Party,
            scopeId: $partyId,
            reason: 'Former member.',
        );

        inTenant($tenant, function () use ($item, $moderator): void {
            expect(fn () => decide($item, $moderator, ModerationDecisionType::Approve))
                ->toThrow(ModerationRefused::class);
        });
    });
});

it('ignores a recusal about a seat that ended before the report', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();
        $partyId = (string) Str::uuid();

        inTenant($tenant, function () use ($issue, $partyId): void {
            OfficeHolding::query()->create([
                'person_id' => (string) Str::uuid(),
                'position_key' => 'ward_chair',
                'constituency_id' => $issue->ward_id,
                'seat_index' => 1,
                'party_id' => $partyId,
                'start_date' => now()->subYears(6)->toDateString(),
                'end_date' => now()->subYears(2)->toDateString(),
                'end_reason' => 'term_end',
            ]);
        });

        app(AddRecusal::class)->handle(
            actor: $moderator,
            staff: $moderator,
            scope: RecusalScope::Party,
            scopeId: $partyId,
        );

        // A conflict of interest is about the present. A party that held this
        // ward two terms ago is history, and treating history as a conflict
        // would eventually recuse everybody from everything.
        inTenant($tenant, function () use ($item, $moderator): void {
            decide($item, $moderator, ModerationDecisionType::Approve);

            expect($item->refresh()->state)->toBe(ModerationState::Approved);
        });
    });
});

it('will not let an affiliated moderator approve or reject on their own', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();

        inTenant($tenant, function () use ($item, $affiliated): void {
            foreach ([ModerationDecisionType::Approve, ModerationDecisionType::Archive] as $decision) {
                $refusal = null;

                try {
                    decide($item, $affiliated, $decision);
                } catch (ModerationRefused $exception) {
                    $refusal = $exception;
                }

                expect($refusal?->type())->toBe('needs-second-approval');
            }

            // Rejecting matters as much as approving: an affiliated moderator
            // quietly burying a report about their own party's ward is the
            // abuse D-002 is most worried about.
            $refusal = null;

            try {
                decide($item, $affiliated, ModerationDecisionType::Reject, reason: RejectionReason::Spam);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            expect($refusal?->type())->toBe('needs-second-approval')
                ->and($item->refresh()->state)->toBe(ModerationState::Pending);
        });
    });
});

it('lets an affiliated moderator flag or ask for review on their own', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();

        // Neither settles anything — both say "somebody else look at this" —
        // so requiring a second pair of eyes would mean two people to ask for
        // a second pair of eyes.
        inTenant($tenant, function () use ($item, $affiliated): void {
            decide($item, $affiliated, ModerationDecisionType::Flag, reason: RejectionReason::UnsafeContent);
            expect($item->refresh()->state)->toBe(ModerationState::Flagged);

            decide($item, $affiliated, ModerationDecisionType::NeedsReview);
            expect($item->refresh()->state)->toBe(ModerationState::NeedsReview);
        });
    });
});

it('publishes a proposal only once somebody of another affiliation confirms it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();
        $other = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $issue, $affiliated, $other): void {
            $proposal = decide(
                $item,
                $affiliated,
                ModerationDecisionType::RequestSecondApproval,
                proposes: ModerationDecisionType::Approve,
            );

            // The proposal settles nothing. That is the whole point: the
            // report is still pending, because nobody has approved it.
            expect($proposal->proposes)->toBe(ModerationDecisionType::Approve)
                ->and($item->refresh()->state)->toBe(ModerationState::Pending)
                ->and($issue->refresh()->moderation_state)->toBe(ModerationState::Pending)
                ->and($item->awaitsConfirmation())->toBeTrue();

            decide($item, $other, ModerationDecisionType::Confirm);

            expect($item->refresh()->state)->toBe(ModerationState::Approved)
                ->and($issue->refresh()->moderation_state)->toBe(ModerationState::Approved)
                ->and($item->awaitsConfirmation())->toBeFalse();
        });
    });
});

it('will not let the proposer confirm their own proposal', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();

        inTenant($tenant, function () use ($item, $affiliated): void {
            decide($item, $affiliated, ModerationDecisionType::RequestSecondApproval, proposes: ModerationDecisionType::Approve);

            $refusal = null;

            try {
                decide($item, $affiliated, ModerationDecisionType::Confirm);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            expect($refusal?->type())->toBe('cannot-confirm')
                ->and($item->refresh()->state)->toBe(ModerationState::Pending);
        });
    });
});

it('will not let a colleague of the same party confirm it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $party = (string) Str::uuid();
        $one = affiliatedModerator($party);
        $two = affiliatedModerator($party);

        inTenant($tenant, function () use ($item, $one, $two): void {
            decide($item, $one, ModerationDecisionType::RequestSecondApproval, proposes: ModerationDecisionType::Approve);

            expect(fn () => decide($item, $two, ModerationDecisionType::Confirm))
                ->toThrow(ModerationRefused::class);

            // And declining goes through the same gate, deliberately: a
            // colleague who could not have confirmed must not be able to kill
            // it either.
            expect(fn () => decide($item, $two, ModerationDecisionType::DeclineConfirmation, reason: RejectionReason::Spam))
                ->toThrow(ModerationRefused::class);
        });
    });
});

it('lets a member of a different party confirm', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $one = affiliatedModerator((string) Str::uuid());
        $two = affiliatedModerator((string) Str::uuid());

        inTenant($tenant, function () use ($item, $one, $two): void {
            decide($item, $one, ModerationDecisionType::RequestSecondApproval, proposes: ModerationDecisionType::Approve);
            decide($item, $two, ModerationDecisionType::Confirm);

            expect($item->refresh()->state)->toBe(ModerationState::Approved);
        });
    });
});

it('sends a declined proposal back for review rather than refusing the report', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();
        $other = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $issue, $affiliated, $other): void {
            decide(
                $item,
                $affiliated,
                ModerationDecisionType::RequestSecondApproval,
                proposes: ModerationDecisionType::Reject,
                reason: RejectionReason::Spam,
            );

            decide($item, $other, ModerationDecisionType::DeclineConfirmation, reason: RejectionReason::NotACivicIssue);

            // Two people disagreed. The report has still not been decided, so
            // it goes back into the queue — it is not rejected, and it is not
            // published.
            expect($item->refresh()->state)->toBe(ModerationState::NeedsReview)
                ->and($issue->refresh()->moderation_state)->toBe(ModerationState::NeedsReview);
        });
    });
});

it('carries the reason on a proposed rejection, so the confirmer knows what they are confirming', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();

        inTenant($tenant, function () use ($item, $affiliated): void {
            expect(fn () => decide(
                $item,
                $affiliated,
                ModerationDecisionType::RequestSecondApproval,
                proposes: ModerationDecisionType::Reject,
            ))->toThrow(ModerationRefused::class);

            $proposal = decide(
                $item,
                $affiliated,
                ModerationDecisionType::RequestSecondApproval,
                proposes: ModerationDecisionType::Reject,
                reason: RejectionReason::Duplicate,
            );

            expect($proposal->reason_code)->toBe(RejectionReason::Duplicate);
        });
    });
});

it('refuses a proposal of something that settles nothing', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator): void {
            expect(fn () => decide(
                $item,
                $moderator,
                ModerationDecisionType::RequestSecondApproval,
                proposes: ModerationDecisionType::NeedsReview,
            ))->toThrow(ModerationRefused::class);

            expect(fn () => decide($item, $moderator, ModerationDecisionType::RequestSecondApproval))
                ->toThrow(ModerationRefused::class);

            // And the other way round: only a proposal proposes.
            expect(fn () => decide(
                $item,
                $moderator,
                ModerationDecisionType::Approve,
                proposes: ModerationDecisionType::Approve,
            ))->toThrow(ModerationRefused::class);
        });
    });
});

it('holds a settling decision while a proposal is waiting, and lets review break the deadlock', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $affiliated, $moderator): void {
            decide($item, $affiliated, ModerationDecisionType::RequestSecondApproval, proposes: ModerationDecisionType::Approve);

            $refusal = null;

            try {
                decide($item, $moderator, ModerationDecisionType::Approve);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            expect($refusal?->type())->toBe('proposal-already-pending');

            /*
             * The way out. In a small municipality there may be nobody of a
             * different affiliation to confirm, and an item nobody can answer
             * would otherwise sit in the queue forever. Review settles
             * nothing and publishes nothing — it withdraws the proposal by
             * being newer than it.
             */
            decide($item, $moderator, ModerationDecisionType::NeedsReview);

            expect($item->refresh()->awaitsConfirmation())->toBeFalse();

            decide($item, $moderator, ModerationDecisionType::Approve);

            expect($item->refresh()->state)->toBe(ModerationState::Approved);
        });
    });
});

it('refuses a confirmation when nothing is waiting', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator): void {
            $refusal = null;

            try {
                decide($item, $moderator, ModerationDecisionType::Confirm);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            expect($refusal?->type())->toBe('no-pending-proposal');
        });
    });
});

it('needs two pairs of eyes on a restricted item whoever decides it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();
        $other = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator, $other): void {
            $item->forceFill(['is_restricted' => true])->save();

            $refusal = null;

            try {
                decide($item, $moderator, ModerationDecisionType::Approve);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            // Nobody here has declared an affiliation. The flag is the item's,
            // not the actor's, and it applies all the same.
            expect($refusal?->type())->toBe('needs-second-approval');

            decide($item, $moderator, ModerationDecisionType::RequestSecondApproval, proposes: ModerationDecisionType::Approve);
            decide($item, $other, ModerationDecisionType::Confirm);

            expect($item->refresh()->state)->toBe(ModerationState::Approved);
        });
    });
});

it('refuses a new decision on a settled item, and takes a reopening', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $moderator): void {
            decide($item, $moderator, ModerationDecisionType::Reject, reason: RejectionReason::Spam);

            $refusal = null;

            try {
                decide($item, $moderator, ModerationDecisionType::Approve);
            } catch (ModerationRefused $exception) {
                $refusal = $exception;
            }

            expect($refusal?->type())->toBe('item-already-decided');

            decide($item, $moderator, ModerationDecisionType::NeedsReview);
            decide($item, $moderator, ModerationDecisionType::Approve);

            expect($item->refresh()->state)->toBe(ModerationState::Approved);
        });
    });
});

it('tells central about a settled item and says nothing about a proposal', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = queuedReport($tenant, $path);
        $affiliated = affiliatedModerator();
        $other = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $affiliated, $other): void {
            $before = OutboxEvent::query()->where('event_type', RecordModerationDecision::DECIDED)->count();

            decide($item, $affiliated, ModerationDecisionType::RequestSecondApproval, proposes: ModerationDecisionType::Approve);

            // A half-made decision about a citizen's report has no business
            // in a central index.
            expect(OutboxEvent::query()->where('event_type', RecordModerationDecision::DECIDED)->count())->toBe($before);

            decide($item, $other, ModerationDecisionType::Confirm);

            $event = OutboxEvent::query()
                ->where('event_type', RecordModerationDecision::DECIDED)
                ->latest('created_at')
                ->firstOrFail();

            expect($event->subject_type)->toBe('issue')
                ->and($event->subject_id)->toBe($item->subject_id)
                ->and($event->payload['state'])->toBe('approved');
        });
    });
});

it('audits every decision in the municipality, without copying the note', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);
        $moderator = unaffiliatedModerator();

        inTenant($tenant, function () use ($item, $issue, $moderator): void {
            decide(
                $item,
                $moderator,
                ModerationDecisionType::Reject,
                reason: RejectionReason::PersonalData,
                note: 'Contains a phone number and a house number.',
            );

            $event = TenantAuditEvent::query()
                ->where('action', RecordModerationDecision::AUDIT_DECIDED)
                ->firstOrFail();

            expect($event->actor_id)->toBe($moderator->id)
                ->and($event->subject_type)->toBe('issue')
                ->and($event->subject_id)->toBe($issue->id)
                ->and($event->changes['decision'])->toBe('reject')
                ->and($event->changes['reason_code'])->toBe('personal_data')
                ->and($event->changes['has_note'])->toBeTrue()
                ->and($event->changes['state'])->toBe('rejected');

            // The note is a moderator's own words about a citizen's report. It
            // lives in moderation_decisions; a second copy in another
            // append-only table would outlive the report it was about.
            expect(json_encode($event->changes))->not->toContain('phone number');
        });
    });
});

it('keeps one item per report, however many times the queue is asked to take it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = queuedReport($tenant, $path);

        inTenant($tenant, function () use ($issue, $item): void {
            $again = app(EnqueueModerationItem::class)->handle(
                subject: ModerationSubject::Issue,
                subjectId: $issue->id,
                wardId: $issue->ward_id,
            );

            expect($again->id)->toBe($item->id)
                ->and(ModerationItem::query()->count())->toBe(1);
        });
    });
});
