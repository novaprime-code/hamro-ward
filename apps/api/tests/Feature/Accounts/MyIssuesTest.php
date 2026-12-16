<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\IndexUserIssue;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Actions\RecordLifecycleChange;
use App\Modules\Issues\Enums\IssueLanguage;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\ModerationQueue;
use App\Modules\Moderation\Enums\RejectionReason;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Publishing\Actions\IndexPersonPage;
use App\Modules\Publishing\Jobs\DispatchTenantOutbox;
use App\Modules\Publishing\Models\ProcessedOutboxEvent;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use App\Modules\Tenancy\Models\OutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

/*
| My reports (HW-E30-F03-T01; FR-ACC-06, docs/12 §4.3 and §14). Acceptance
| criteria, in the backlog's words:
|   - Reports from multiple tenants listed together, newest first
|   - Detail opens owning tenant and checks reporter_user_id
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * Files a report in a municipality the way SubmitIssue does — the row, its
 * first timeline step, and the outbox event — without going through the HTTP
 * endpoint, whose rate limits and Turnstile are IssueSubmissionTest's subject.
 *
 * @param  array<string, mixed>  $overrides
 */
function reportBy(Tenant $tenant, ?User $reporter, array $overrides = [], int $wardNumber = 1): Issue
{
    return inTenant($tenant, function () use ($tenant, $reporter, $overrides, $wardNumber): Issue {
        $ward = TenantAdminUnit::query()
            ->where('level', AdminLevel::Ward->value)
            ->where('ward_number', $wardNumber)
            ->sole();

        $issue = Issue::query()->create([
            'public_id' => IssuePublicId::generate($tenant->tenant_key),
            'ward_id' => $ward->id,
            'category_key' => 'drainage',
            'title' => 'Blocked drain by the school',
            'description' => 'The drain has overflowed onto the road since Tuesday.',
            'language' => IssueLanguage::En,
            'reporter_user_id' => $reporter?->id,
            'reporter_relationship' => ReporterRelationship::PermanentAddress,
            'client_fingerprint' => hash('sha256', 'my-issues-test'),
            'moderation_state' => ModerationState::Pending,
        ]);

        if ($overrides !== []) {
            $issue->forceFill($overrides)->save();
        }

        IssueStatusEvent::query()->create([
            'issue_id' => $issue->id,
            'from_status' => null,
            'to_status' => LifecycleStatus::Open,
        ]);

        app(RecordOutboxEvent::class)->handle('issue.submitted', 'issue', $issue->id, [
            'ward_id' => $ward->id,
            'public_id' => $issue->public_id,
            'reporter_user_id' => $reporter?->id,
        ]);

        return $issue;
    });
}

/** Drains the municipality's outbox, as the scheduler does every minute. */
function drain(Tenant $tenant): void
{
    app(DispatchTenantOutbox::class, ['tenantId' => $tenant->id])->handle(
        app(TenantManager::class),
        app(IndexPersonPage::class),
        app(IndexUserIssue::class),
    );
}

/** @return array<string, mixed>|null */
function indexRowFor(Issue $issue): ?array
{
    $row = UserIssueIndexEntry::query()->where('issue_id', $issue->id)->first();

    if ($row === null) {
        return null;
    }

    return [
        'public_id' => $row->public_id,
        'title' => $row->title,
        'moderation_state' => $row->moderation_state->value,
        'lifecycle_status' => $row->lifecycle_status->value,
        'user_id' => $row->user_id,
    ];
}

it('indexes a report centrally when the municipality drains its outbox', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);

        // Nothing central until the drain runs: the outbox is the only way a
        // tenant change reaches central (docs/12 §4.3).
        expect(indexRowFor($issue))->toBeNull();

        drain($tenant);

        expect(indexRowFor($issue))->toMatchArray([
            'public_id' => $issue->public_id,
            'title' => 'Blocked drain by the school',
            'moderation_state' => 'pending',
            'lifecycle_status' => 'open',
            'user_id' => $citizen->id,
        ]);
    });
});

it('keeps the central row in step when a report is approved and then resolved', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);
        drain($tenant);

        // Approval, as RecordModerationDecision writes it.
        inTenant($tenant, function () use ($issue): void {
            $issue->forceFill([
                'moderation_state' => ModerationState::Approved,
                'published_at' => now(),
            ])->save();

            app(RecordOutboxEvent::class)->handle('moderation.decided', 'issue', $issue->id, [
                'state' => 'approved',
            ]);
        });

        drain($tenant);

        expect(indexRowFor($issue))->toMatchArray(['moderation_state' => 'approved']);

        // And a timeline move, which before HW-E30-F03-T01 had no case in the
        // drain at all: the event stayed pending forever and central never
        // heard that a report had been resolved.
        inTenant($tenant, function () use ($issue): void {
            $issue->forceFill(['lifecycle_status' => LifecycleStatus::Resolved])->save();

            app(RecordOutboxEvent::class)->handle(RecordLifecycleChange::CHANGED, 'issue', $issue->id, [
                'from' => 'open',
                'to' => 'resolved',
            ]);
        });

        drain($tenant);

        expect(indexRowFor($issue))->toMatchArray(['lifecycle_status' => 'resolved'])
            ->and(inTenant($tenant, fn () => OutboxEvent::query()->pending()->count()))->toBe(0);
    });
});

it('lists one citizen\'s reports from several municipalities together, newest activity first', function (): void {
    withTenantDatabase(function (Tenant $alpha): void {
        withTenantDatabase(function (Tenant $beta) use ($alpha): void {
            publishAncestorsOf($alpha);
            publishAncestorsOf($beta);

            $citizen = User::factory()->create();

            $older = reportBy($alpha, $citizen, ['title' => 'Reported in alpha first']);
            $newer = reportBy($beta, $citizen, ['title' => 'Reported in beta after']);

            drain($alpha);
            drain($beta);

            /*
             * The order is by what MOVED, not by what was filed: the alpha
             * report is the older one, and deciding it today puts it at the
             * top. That is the whole reason the list is ordered by
             * updated_at.
             */
            UserIssueIndexEntry::query()->where('issue_id', $older->id)
                ->update(['updated_at' => Carbon::parse('2026-12-14 10:00:00')]);
            UserIssueIndexEntry::query()->where('issue_id', $newer->id)
                ->update(['updated_at' => Carbon::parse('2026-12-13 10:00:00')]);

            $response = testCase()->actingAs($citizen)->getJson('/api/v1/me/issues')->assertOk();

            expect($response->json('data'))->toHaveCount(2)
                ->and($response->json('data.0.title'))->toBe('Reported in alpha first')
                ->and($response->json('data.1.title'))->toBe('Reported in beta after')
                ->and($response->json('meta.total'))->toBe(2)
                // Each row says where it is, because the screen groups by
                // municipality (HW-E30-F03-T02).
                ->and($response->json('data.0.ward.slug_path'))->toBe(tenantPath($alpha))
                ->and($response->json('data.1.ward.slug_path'))->toBe(tenantPath($beta))
                ->and($response->json('data.0.ward.number'))->toBe(1)
                // Pending, so there is no public page to link to.
                ->and($response->json('data.0.published'))->toBeFalse();

            // Never cached: a list of what one person reported is as
            // identifying as a list of where they live.
            // Never cached, whatever order the framework prints the
            // directives in.
            $response->assertHeader('Cache-Control', 'no-store, private');
        }, tenantWithPublishedWards());
    }, tenantWithPublishedWards());
});

it('lists nothing for an account that has reported nothing, and refuses a stranger', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $reporter = User::factory()->create();
        $bystander = User::factory()->create();

        reportBy($tenant, $reporter);
        drain($tenant);

        testCase()->actingAs($bystander)->getJson('/api/v1/me/issues')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });
});

it('refuses a signed-out visitor rather than answering an empty list', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);
        drain($tenant);

        /*
         * 401, not an empty list: an empty list reads as "you have no
         * reports", which is a different and wrong thing to tell somebody who
         * is simply not signed in. Its own test, because actingAs() sets the
         * session for the rest of the test case and cannot be undone within
         * one.
         */
        testCase()->getJson('/api/v1/me/issues')->assertUnauthorized();
        testCase()->getJson("/api/v1/me/issues/{$issue->public_id}")->assertUnauthorized();
    });
});

it('answers a pending report to its own reporter, with no public page anywhere', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);
        drain($tenant);

        $response = testCase()->actingAs($citizen)
            ->getJson("/api/v1/me/issues/{$issue->public_id}")
            ->assertOk();

        expect($response->json('data.title'))->toBe('Blocked drain by the school')
            ->and($response->json('data.description'))->toBe('The drain has overflowed onto the road since Tuesday.')
            ->and($response->json('data.moderation_state'))->toBe('pending')
            ->and($response->json('data.published'))->toBeFalse()
            ->and($response->json('data.refusal'))->toBeNull()
            ->and($response->json('data.ward.slug_path'))->toBe("{$path}/1");

        $response->assertHeader('Cache-Control', 'no-store, private');

        // The same report, asked for the way the public asks: not there.
        testCase()->getJson("/api/v1/issues/{$issue->public_id}")->assertNotFound();
        testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$issue->public_id}")->assertNotFound();
    });
});

it('refuses one citizen another citizen\'s report in the same municipality', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();

        $myReport = reportBy($tenant, $mine);
        $theirReport = reportBy($tenant, $theirs);
        drain($tenant);

        testCase()->actingAs($mine)->getJson("/api/v1/me/issues/{$myReport->public_id}")->assertOk();

        /*
         * 404, and the same 404 as an unknown code. Anything else would make
         * this endpoint a way of asking "did somebody report this, and was it
         * them?" about any tracking code.
         */
        testCase()->actingAs($mine)->getJson("/api/v1/me/issues/{$theirReport->public_id}")->assertNotFound();
        testCase()->actingAs($mine)->getJson('/api/v1/me/issues/ffff-ZZZZZZZZZZ')->assertNotFound();
    });
});

it('keeps each municipality\'s reports to their own reporter', function (): void {
    withTenantDatabase(function (Tenant $alpha): void {
        withTenantDatabase(function (Tenant $beta) use ($alpha): void {
            publishAncestorsOf($alpha);
            publishAncestorsOf($beta);

            $inAlpha = User::factory()->create();
            $inBeta = User::factory()->create();

            $alphaReport = reportBy($alpha, $inAlpha, ['title' => 'Alpha only, please']);
            $betaReport = reportBy($beta, $inBeta, ['title' => 'Beta only, please']);

            drain($alpha);
            drain($beta);

            // Each reporter reaches their own report in their own
            // municipality, by a code that names it.
            foreach ([[$inAlpha, $alphaReport, 'Alpha only, please'], [$inBeta, $betaReport, 'Beta only, please']] as [$user, $report, $title]) {
                $body = testCase()->actingAs($user)
                    ->getJson("/api/v1/me/issues/{$report->public_id}")
                    ->assertOk()
                    ->json();

                expect(json_encode($body, JSON_THROW_ON_ERROR))->toContain($title);
            }

            // And neither reaches the other's, although both municipalities
            // are live and the endpoint resolves its own tenant.
            testCase()->actingAs($inAlpha)->getJson("/api/v1/me/issues/{$betaReport->public_id}")->assertNotFound();
            testCase()->actingAs($inBeta)->getJson("/api/v1/me/issues/{$alphaReport->public_id}")->assertNotFound();
        }, tenantWithPublishedWards());
    }, tenantWithPublishedWards());
});

it('tells a reporter why their report was refused, by reason code and not by the moderator\'s note', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);
        $moderator = StaffUser::factory()->twoFactorConfirmed()->create();

        inTenant($tenant, function () use ($issue, $moderator): void {
            $item = ModerationItem::query()->create([
                'subject_type' => 'issue',
                'subject_id' => $issue->id,
                'ward_id' => $issue->ward_id,
                'queue' => ModerationQueue::Issues,
                'state' => ModerationState::Rejected,
                'due_at' => now(),
            ]);

            ModerationDecision::query()->create([
                'moderation_item_id' => $item->id,
                'decision' => ModerationDecisionType::Reject,
                'reason_code' => RejectionReason::NotACivicIssue,
                'note' => 'Looks like a neighbour dispute, not a ward matter.',
                'actor_staff_id' => $moderator->id,
            ]);

            $issue->forceFill(['moderation_state' => ModerationState::Rejected])->save();

            app(RecordOutboxEvent::class)->handle('moderation.decided', 'issue', $issue->id, ['state' => 'rejected']);
        });

        drain($tenant);

        $response = testCase()->actingAs($citizen)
            ->getJson("/api/v1/me/issues/{$issue->public_id}")
            ->assertOk();

        expect($response->json('data.refusal.state'))->toBe('rejected')
            ->and($response->json('data.refusal.reason'))->toBe('not_a_civic_issue')
            ->and($response->json('data.refusal.at'))->not->toBeNull();

        /*
         * The note is a moderator's working words to other moderators. The
         * reporter is owed the category of the refusal, not the aside.
         */
        expect(json_encode($response->json(), JSON_THROW_ON_ERROR))
            ->not->toContain('neighbour dispute');
    });
});

it('stops listing a report once the municipality unlinks its reporter', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);
        drain($tenant);

        expect(indexRowFor($issue))->not->toBeNull();

        // What a retention purge or an account deletion does in the tenant
        // (docs/12 §15): the report stays, the link to the person goes.
        inTenant($tenant, function () use ($issue): void {
            $issue->forceFill(['reporter_user_id' => null])->save();

            app(RecordOutboxEvent::class)->handle('moderation.decided', 'issue', $issue->id, ['state' => 'approved']);
        });

        drain($tenant);

        expect(indexRowFor($issue))->toBeNull();

        testCase()->actingAs($citizen)->getJson('/api/v1/me/issues')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });
});

it('backfills reports filed before the index existed, and is safe to run twice', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);

        /*
         * The state this feature actually arrives into: the submission's
         * outbox event has already been stamped by an older deploy, so the
         * drain will never look at it again and the report would be missing
         * from its reporter's list forever.
         */
        inTenant($tenant, function () use ($tenant): void {
            foreach (OutboxEvent::query()->pending()->get() as $event) {
                ProcessedOutboxEvent::query()->create([
                    'event_id' => $event->id,
                    'tenant_id' => $tenant->id,
                    'event_type' => $event->event_type,
                ]);

                $event->forceFill(['processed_at' => now()])->save();
            }
        });

        drain($tenant);

        expect(indexRowFor($issue))->toBeNull();

        testCase()->artisan('hw:issues:reindex')->assertSuccessful();

        expect(indexRowFor($issue))->toMatchArray(['public_id' => $issue->public_id]);

        // Idempotent: the same upsert, so a second run converges rather than
        // duplicating or failing on the unique public_id.
        testCase()->artisan('hw:issues:reindex')->assertSuccessful();

        expect(UserIssueIndexEntry::query()->where('issue_id', $issue->id)->count())->toBe(1);
    });
});

it('reads a citizen\'s own tracking code as they typed it', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);
        drain($tenant);

        // Lower case, no dash, and Crockford's look-alikes in both halves —
        // the code read off a receipt over the phone.
        $typed = str_replace(['0', '1'], ['O', 'I'], str_replace('-', '', mb_strtolower($issue->public_id)));

        testCase()->actingAs($citizen)->getJson("/api/v1/me/issues/{$typed}")
            ->assertOk()
            ->assertJsonPath('data.public_id', $issue->public_id);
    });
});

it('is not an endpoint for staff', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $issue = reportBy($tenant, $citizen);
        drain($tenant);

        /*
         * A staff session on the admin host has no reports of its own. 404,
         * the same answer MeController and the saved wards give, rather than
         * an empty list that would imply the question made sense.
         */
        withAdminHost();

        $moderator = StaffUser::factory()->twoFactorConfirmed()->create();

        asStaff($moderator, 'GET', '/me/issues')->assertNotFound();
        asStaff($moderator, 'GET', "/me/issues/{$issue->public_id}")->assertNotFound();
    });
});

it('reads a page of the list without a query per report', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();

        foreach (range(1, 6) as $n) {
            reportBy($tenant, $citizen, ['title' => "Report number {$n} of six"]);
        }

        drain($tenant);

        $central = DB::connection((string) config('tenancy.central_connection'));

        $cost = function (int $rows) use ($citizen, $central): int {
            $central->flushQueryLog();
            $central->enableQueryLog();

            testCase()->actingAs($citizen)->getJson('/api/v1/me/issues')
                ->assertOk()
                ->assertJsonCount($rows, 'data');

            $queries = count($central->getQueryLog());
            $central->disableQueryLog();

            return $queries;
        };

        $forSix = $cost(6);

        // Half the reports away, leaving the shape of the page the same.
        UserIssueIndexEntry::query()->where('user_id', $citizen->id)->limit(3)->get()
            ->each(fn (UserIssueIndexEntry $entry) => UserIssueIndexEntry::query()
                ->where('tenant_id', $entry->tenant_id)
                ->where('issue_id', $entry->issue_id)
                ->delete());

        /*
         * Three reports must cost exactly what six do. A ceiling would pass
         * while an N+1 hid under it; what is asserted is that the number does
         * not move with the number of rows at all.
         */
        expect($cost(3))->toBe($forSix);
    });
});

it('puts a report in its reporter\'s list straight after they send it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $citizen = User::factory()->create();

        /*
         * Through the endpoint, not through reportBy(): what is under test is
         * that submitting queues the drain, which is what makes the receipt's
         * "See my reports" button honest. Without it a citizen taps the button
         * the product just gave them and does not find the report they filed.
         */
        $response = sendReport($citizen, $path, 1)->assertCreated();

        $publicId = $response->json('data.public_id');

        testCase()->actingAs($citizen)->getJson('/api/v1/me/issues')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $publicId)
            ->assertJsonPath('data.0.published', false);
    });
});
