<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\ContentFlag;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueConfirmation;
use App\Modules\Issues\Support\ClientFingerprint;
use App\Modules\Moderation\Enums\ModerationQueue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\GrantTenantRole;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\OutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/*
| What a reader may do about a published report without an account: flag it
| (HW-E11-F03-T02, FR-ISS-13) and say "I see this too" (HW-E11-F04,
| FR-ISS-14).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
    Cache::flush();
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/** @param  array<string, mixed>  $overrides */
function publishedReport(Tenant $tenant, array $overrides = [], ?User $reporter = null): Issue
{
    return reportBy($tenant, $reporter ?? User::factory()->create(), [
        'moderation_state' => ModerationState::Approved,
        'published_at' => now(),
        ...$overrides,
    ]);
}

/**
 * A reader's tap, from a browser of its own.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function readerAct(Issue $issue, string $what, array $body = [], string $browser = 'reader-1', string $ip = '203.0.113.7'): TestResponse
{
    return testCase()
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeaders(['User-Agent' => $browser])
        ->postJson(rtrim((string) config('app.url'), '/')."/api/v1/issues/{$issue->public_id}/{$what}", $body);
}

function flagModerator(Tenant $tenant): StaffUser
{
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();

    app(DeclareAffiliation::class)->handle($staff, false);
    app(GrantTenantRole::class)->handle(operatorAdmin(), $staff, $tenant, TenantRole::Moderator);

    return $staff;
}

function flagItem(Tenant $tenant): ModerationItem
{
    return inTenant($tenant, fn (): ModerationItem => ModerationItem::query()
        ->where('queue', ModerationQueue::Flags)->latest('created_at')->firstOrFail());
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function rule(StaffUser $staff, Tenant $tenant, ModerationItem $item, array $body): TestResponse
{
    return asStaff($staff, 'post', "/staff/tenants/{$tenant->tenant_key}/moderation/items/{$item->id}/decisions", $body);
}

it('queues a flag for a moderator and leaves the report up', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant);

        readerAct($issue, 'flags', ['reason' => 'personal_data', 'details' => 'It gives a phone number.'])
            ->assertCreated()
            ->assertJsonPath('data.received', true)
            ->assertJsonPath('data.review_hours', 24);

        inTenant($tenant, function () use ($issue): void {
            $flag = ContentFlag::query()->sole();
            $item = ModerationItem::query()->where('subject_type', ModerationSubject::ContentFlag)->sole();

            expect($flag->subject_id)->toBe($issue->id)
                ->and($flag->moderation_item_id)->toBe($item->id)
                ->and($item->queue)->toBe(ModerationQueue::Flags)
                ->and($item->ward_id)->toBe($issue->ward_id)
                ->and($item->due_at)->not->toBeNull();

            // The reader's words stay out of the append-only trail.
            expect(DB::connection('tenant')->table('audit_events')->where('action', 'issue.flagged')->sole()->changes)
                ->not->toContain('phone number');
        });

        $this->getJson("/api/v1/issues/{$issue->public_id}")->assertOk();
    });
});

it('wants a reason it knows, and an explanation of "other"', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant);

        readerAct($issue, 'flags')->assertUnprocessable()->assertJsonValidationErrors('reason');
        readerAct($issue, 'flags', ['reason' => 'dislike'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        readerAct($issue, 'flags', ['reason' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('details');
        readerAct($issue, 'flags', ['reason' => 'spam', 'details' => str_repeat('क', 1001)])
            ->assertUnprocessable()->assertJsonValidationErrors('details');

        expect(inTenant($tenant, fn (): int => ContentFlag::query()->count()))->toBe(0);
    });
});

it('gathers many flags on one report into one piece of work', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant, ['title' => 'Drain blocked near the school']);

        readerAct($issue, 'flags', ['reason' => 'spam'], 'reader-1')->assertCreated();
        readerAct($issue, 'flags', ['reason' => 'abusive'], 'reader-2')->assertCreated();
        // The same reader again is answered the same and writes nothing.
        readerAct($issue, 'flags', ['reason' => 'inaccurate'], 'reader-2')->assertCreated();

        $staff = flagModerator($tenant);
        $base = "/staff/tenants/{$tenant->tenant_key}/moderation/items";
        $rows = asStaff($staff, 'get', "{$base}?queue=flags")->assertOk()->json('data');

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['title'])->toBe('Drain blocked near the school')
            ->and($rows[0]['ward_number'])->toBe(1);

        $detail = asStaff($staff, 'get', "{$base}/{$rows[0]['id']}")->assertOk();

        expect($detail->json('data.subject.type'))->toBe('content_flag')
            ->and($detail->json('data.subject.total'))->toBe(2)
            ->and(array_column($detail->json('data.subject.flags'), 'reason'))->toEqualCanonicalizing(['spam', 'abusive'])
            ->and($detail->json('data.subject.report.public_id'))->toBe($issue->public_id)
            ->and($detail->getContent())->not->toContain('fingerprint');
    });
});

it('takes the report down for review when a flag is upheld', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant);
        readerAct($issue, 'flags', ['reason' => 'personal_data'], 'reader-1')->assertCreated();
        readerAct($issue, 'flags', ['reason' => 'spam'], 'reader-2')->assertCreated();

        $staff = flagModerator($tenant);
        rule($staff, $tenant, flagItem($tenant), ['decision' => 'approve'])->assertCreated();

        $reportItem = inTenant($tenant, function () use ($issue): ModerationItem {
            $item = ModerationItem::query()->where('subject_id', $issue->id)->sole();
            $logged = ModerationDecision::query()->where('moderation_item_id', $item->id)->sole();

            expect($issue->refresh()->moderation_state)->toBe(ModerationState::Flagged)
                ->and($item->state)->toBe(ModerationState::Flagged)
                ->and($item->due_at?->isFuture())->toBeTrue()
                ->and($logged->reason_code?->value)->toBe('personal_data')
                // Both flags were answered by the one ruling.
                ->and(ContentFlag::query()->where('state', ModerationState::Approved)->count())->toBe(2)
                // Central's index and the cached pages hear about the report.
                ->and(OutboxEvent::query()->where('subject_id', $issue->id)->where('event_type', 'moderation.decided')->exists())->toBeTrue();

            return $item;
        });

        $this->getJson("/api/v1/issues/{$issue->public_id}")->assertNotFound();

        // And back up again, by the report's own item, with its first date.
        $firstPublished = fn (): ?int => inTenant($tenant, fn () => $issue->refresh()->published_at?->getTimestamp());
        $published = $firstPublished();
        rule($staff, $tenant, $reportItem, ['decision' => 'approve'])->assertCreated();
        $this->getJson("/api/v1/issues/{$issue->public_id}")->assertOk();

        expect($published)->not->toBeNull()->and($firstPublished())->toBe($published);
    });
});

it('leaves the report alone when a flag is dismissed, and asks again if flagged again', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant);
        readerAct($issue, 'flags', ['reason' => 'inaccurate'], 'reader-1')->assertCreated();

        $first = flagItem($tenant);
        rule(flagModerator($tenant), $tenant, $first, ['decision' => 'reject', 'reason_code' => 'spam'])->assertCreated();

        $this->getJson("/api/v1/issues/{$issue->public_id}")->assertOk();

        $this->travel(1)->minutes();
        readerAct($issue, 'flags', ['reason' => 'abusive'], 'reader-2')->assertCreated();

        expect(flagItem($tenant)->id)->not->toBe($first->id)
            ->and(inTenant($tenant, fn (): int => ContentFlag::query()->where('state', ModerationState::Rejected)->count()))->toBe(1);
    });
});

it('does not reopen a report somebody has already ruled on', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant);
        readerAct($issue, 'flags', ['reason' => 'spam'])->assertCreated();
        inTenant($tenant, fn () => $issue->update(['moderation_state' => ModerationState::Archived]));

        rule(flagModerator($tenant), $tenant, flagItem($tenant), ['decision' => 'approve'])->assertCreated();

        expect(inTenant($tenant, fn () => $issue->refresh()->moderation_state))->toBe(ModerationState::Archived);
    });
});

it('counts one confirmation for each client', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant);

        readerAct($issue, 'confirmations', browser: 'reader-1')->assertOk()->assertJsonPath('data.confirmations_count', 1);
        readerAct($issue, 'confirmations', browser: 'reader-1')->assertOk()->assertJsonPath('data.confirmations_count', 1);
        readerAct($issue, 'confirmations', browser: 'reader-2')->assertOk()->assertJsonPath('data.confirmations_count', 2);

        $this->getJson("/api/v1/issues/{$issue->public_id}")
            ->assertJsonPath('data.confirmations_count', 2)
            // A count is not a decision: staff move the timeline, not taps.
            ->assertJsonPath('data.lifecycle_status', LifecycleStatus::Open->value);

        expect(inTenant($tenant, fn (): int => IssueConfirmation::query()->count()))->toBe(2);
    });
});

it('does not count the reporter, and does not say that is why', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $reporter = User::factory()->create();
        $issue = publishedReport($tenant, [
            'client_fingerprint' => ClientFingerprint::hash('203.0.113.7', 'the-reporters-phone', now()),
        ], $reporter);

        $fromTheirPhone = readerAct($issue, 'confirmations', browser: 'the-reporters-phone')->assertOk();

        $this->actingAs($reporter, 'web');
        $signedIn = readerAct($issue, 'confirmations', browser: 'another-browser')->assertOk();

        // Whoever shares that connection learns nothing about who reported.
        expect($fromTheirPhone->json('data'))->toBe(['confirmations_count' => 0])
            ->and($signedIn->json('data'))->toBe(['confirmations_count' => 0]);
    });
});

it('stops one address confirming a report by inventing browsers', function (): void {
    config(['issues.confirmations.per_address_per_report' => 2]);

    withLiveMunicipality(function (Tenant $tenant): void {
        $issue = publishedReport($tenant);

        readerAct($issue, 'confirmations', browser: 'a')->assertOk();
        readerAct($issue, 'confirmations', browser: 'b')->assertOk();
        readerAct($issue, 'confirmations', browser: 'c')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('type', '/problems/too-many-confirmations')
            ->assertJsonPath('reason', 'connection_daily');

        readerAct($issue, 'confirmations', browser: 'c', ip: '198.51.100.4')->assertOk()
            ->assertJsonPath('data.confirmations_count', 3);
    });
});

it('limits how many reports one client may flag', function (): void {
    config(['issues.flags.per_client_per_hour' => 1]);

    withLiveMunicipality(function (Tenant $tenant): void {
        readerAct(publishedReport($tenant), 'flags', ['reason' => 'spam'])->assertCreated();
        readerAct(publishedReport($tenant), 'flags', ['reason' => 'spam'])
            ->assertStatus(429)
            ->assertJsonPath('type', '/problems/too-many-flags')
            ->assertJsonPath('reason', 'connection_hourly');
    });
});

it('answers 404 for a report that is not published', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $pending = reportBy($tenant, User::factory()->create());

        readerAct($pending, 'flags', ['reason' => 'spam'])->assertNotFound();
        readerAct($pending, 'confirmations')->assertNotFound();

        expect(inTenant($tenant, fn (): int => ContentFlag::query()->count() + IssueConfirmation::query()->count()))->toBe(0);
    });
});

it('writes into the municipality the code names and no other', function (): void {
    withLiveMunicipality(function (Tenant $one): void {
        withLiveMunicipality(function (Tenant $other) use ($one): void {
            $issue = publishedReport($one);

            readerAct($issue, 'flags', ['reason' => 'spam'])->assertCreated();
            readerAct($issue, 'confirmations')->assertOk();

            $rows = fn (): int => ContentFlag::query()->count() + IssueConfirmation::query()->count();

            expect(inTenant($one, $rows))->toBe(2)->and(inTenant($other, $rows))->toBe(0);
        });
    });
});
