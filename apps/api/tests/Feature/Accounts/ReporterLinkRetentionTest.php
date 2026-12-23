<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\PurgeReporterLinks;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Issues\Actions\RecordLifecycleChange;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The other half of docs/12 §15's retention sentence: "the link is removed 90
| days after resolution or on account deletion". Account deletion is
| AccountDeletionTest's subject; this is the 90 days.
|
| `issues.reporter_link_purge_after` has existed since the table was created
| and until HW-E30-F03-T03 nothing wrote it and nothing read it, so the rule
| was documented and not enforced. These tests are what enforce it.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/** An approved report with a reporter, ready to be moved along its timeline. */
function approvedReport(Tenant $tenant, User $citizen): Issue
{
    return reportBy($tenant, $citizen, [
        'moderation_state' => ModerationState::Approved->value,
        'published_at' => now(),
    ]);
}

/** Moves a report's public timeline, as a moderator does. */
function moveTo(Tenant $tenant, Issue $issue, LifecycleStatus $to): Issue
{
    return inTenant($tenant, function () use ($issue, $to): Issue {
        $staff = StaffUser::factory()->twoFactorConfirmed()->create();
        $fresh = Issue::query()->findOrFail($issue->id);

        app(RecordLifecycleChange::class)->handle($fresh, $staff, $to);

        return Issue::query()->findOrFail($issue->id);
    });
}

it('starts the clock when a report is resolved', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = approvedReport($tenant, $citizen);

        // Nothing to purge while the problem is still open.
        expect(inTenant($tenant, fn () => Issue::query()->findOrFail($issue->id))->reporter_link_purge_after)
            ->toBeNull();

        $resolved = moveTo($tenant, $issue, LifecycleStatus::Resolved);

        expect($resolved->reporter_link_purge_after?->toDateString())
            ->toBe(now()->addDays(PurgeReporterLinks::DAYS)->toDateString());
    });
});

it('stops the clock when a resolved report is reopened', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = approvedReport($tenant, $citizen);

        moveTo($tenant, $issue, LifecycleStatus::Resolved);
        $reopened = moveTo($tenant, $issue, LifecycleStatus::InProgress);

        /*
         * A drain that was called fixed and blocked again is the most
         * important thing this timeline can show, and the person who can say
         * it is not fixed is the reporter. Forgetting them while the problem
         * is open again would be exactly the wrong moment.
         */
        expect($reopened->reporter_link_purge_after)->toBeNull();
    });
});

it('moves the date forward when a report is resolved a second time', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = approvedReport($tenant, $citizen);

        moveTo($tenant, $issue, LifecycleStatus::Resolved);

        $this->travel(40)->days();

        moveTo($tenant, $issue, LifecycleStatus::InProgress);
        $again = moveTo($tenant, $issue, LifecycleStatus::Resolved);

        // 90 days from the LATEST resolution, not from the first.
        expect($again->reporter_link_purge_after?->toDateString())
            ->toBe(now()->addDays(PurgeReporterLinks::DAYS)->toDateString());
    });
});

it('lets go of the link once the 90 days are up, and not before', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = approvedReport($tenant, $citizen);

        moveTo($tenant, $issue, LifecycleStatus::Resolved);

        $this->travel(89)->days();

        expect(inTenant($tenant, fn (): int => app(PurgeReporterLinks::class)->handle()))->toBe(0)
            ->and(inTenant($tenant, fn () => Issue::query()->findOrFail($issue->id))->reporter_user_id)
            ->toBe($citizen->id);

        $this->travel(2)->days();

        expect(inTenant($tenant, fn (): int => app(PurgeReporterLinks::class)->handle()))->toBe(1);

        $after = inTenant($tenant, fn () => Issue::query()->findOrFail($issue->id));

        /*
         * The report stays. It is a community record of a problem in a ward
         * and the ward office acted on it; what goes is the line connecting
         * it to a named citizen.
         */
        expect($after->reporter_user_id)->toBeNull()
            ->and($after->reporter_link_purge_after)->toBeNull()
            ->and($after->lifecycle_status)->toBe(LifecycleStatus::Resolved)
            ->and($after->title)->not->toBeEmpty()
            // Kept for the same reason it is kept on a deleted account's
            // reports: with no account behind it, it describes nobody.
            ->and($after->reporter_relationship)->not->toBeNull();
    });
});

it('leaves an unresolved report’s reporter alone', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = approvedReport($tenant, $citizen);

        $this->travel(400)->days();

        expect(inTenant($tenant, fn (): int => app(PurgeReporterLinks::class)->handle()))->toBe(0)
            ->and(inTenant($tenant, fn () => Issue::query()->findOrFail($issue->id))->reporter_user_id)
            ->toBe($citizen->id);
    });
});

it('takes the purged report out of the citizen’s own list', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = approvedReport($tenant, $citizen);

        drain($tenant);
        expect(UserIssueIndexEntry::query()->where('issue_id', $issue->id)->exists())->toBeTrue();

        moveTo($tenant, $issue, LifecycleStatus::Resolved);
        $this->travel(91)->days();

        inTenant($tenant, fn (): int => app(PurgeReporterLinks::class)->handle());

        /*
         * The purge is a tenant-side change, so central hears about it the way
         * it hears about every other one: through the outbox (docs/12 §4.3).
         * The lifecycle move already queued an event, and IndexUserIssue turns
         * a report with no reporter into a delete.
         */
        drain($tenant);

        expect(UserIssueIndexEntry::query()->where('issue_id', $issue->id)->exists())->toBeFalse();
    });
});

it('is safe to run when there is nothing to do', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        expect(inTenant($tenant, fn (): int => app(PurgeReporterLinks::class)->handle()))->toBe(0);
    });
});
