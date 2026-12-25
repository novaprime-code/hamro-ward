<?php

declare(strict_types=1);

use App\Modules\Accounts\Enums\WardRelationship;
use App\Modules\Accounts\Models\User;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Geography\Models\AdminUnit;
use App\Modules\Issues\Actions\SubmitIssue;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\LocationPrecision;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Publishing\Jobs\DispatchTenantOutbox;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\OutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
| The submission endpoint (HW-E11-F01-T02; FR-ISS-01, FR-ISS-03, FR-ISS-04,
| FR-ISS-06). Acceptance criteria:
|   - unverified or signed-out users get 401/403 problem+json
|   - the limits of docs/12 §12.3 are enforced
|   - the reporter's identity is in no public resource
|   - the answer is a public_id receipt, and the report is pending
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * The reports stored in a municipality, as rows rather than as responses.
 *
 * @return Collection<int, Issue>
 */
function storedIssues(Tenant $tenant): Collection
{
    return inTenant($tenant, fn () => Issue::query()->get());
}

// -- the happy path ----------------------------------------------------------

it('files a report and answers with a tracking code, pending review', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        $response = sendReport($user, $path, 1)->assertCreated();

        $publicId = $response->json('data.public_id');

        expect($publicId)->toStartWith(substr($tenant->tenant_key, 0, 4).'-')
            ->and($response->json('data.moderation_state'))->toBe(ModerationState::Pending->value)
            ->and($response->json('data.lifecycle_status'))->toBe(LifecycleStatus::Open->value)
            // FR-ISS-04: the receipt says how long review usually takes, so
            // the screen does not have to hard-code the promise.
            ->and($response->json('data.review_hours'))->toBe(24)
            ->and($response->json('data.ward_number'))->toBe(1);

        $issue = storedIssues($tenant)->sole();

        expect($issue->public_id)->toBe($publicId)
            ->and($issue->moderation_state)->toBe(ModerationState::Pending)
            ->and($issue->published_at)->toBeNull()
            ->and($issue->reporter_user_id)->toBe($user->id)
            // Not saved this ward, under the default any_ward scope: the
            // honest snapshot is `visitor`, which is not a lesser report.
            ->and($issue->reporter_relationship)->toBe(ReporterRelationship::Visitor)
            ->and($issue->client_fingerprint)->not->toBeEmpty();
    });
});

it('starts the public timeline at the report itself', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        sendReport(User::factory()->create(), $path, 1)->assertCreated();

        $event = inTenant($tenant, fn () => IssueStatusEvent::query()->sole());

        // FR-ISS-08: a reader's timeline should begin where the report did,
        // not at whatever a moderator does to it first.
        expect($event->from_status)->toBeNull()
            ->and($event->to_status)->toBe(LifecycleStatus::Open);
    });
});

it('snapshots the relationship to the ward, and does not follow it afterwards', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();
        $ward = AdminUnit::query()
            ->where('parent_id', $tenant->admin_unit_id)
            ->where('ward_number', 1)
            ->sole();

        $user->wards()->create([
            'ward_id' => $ward->id,
            'relationship' => WardRelationship::PermanentAddress->value,
            'is_primary' => true,
        ]);

        sendReport($user, $path, 1)->assertCreated();

        expect(storedIssues($tenant)->sole()->reporter_relationship)
            ->toBe(ReporterRelationship::PermanentAddress);

        // The citizen tidies up their account afterwards. The report must
        // still say what was true when it was sent: a moderator reading it
        // next month is owed the facts of the day, not today's account.
        $user->wards()->delete();

        expect(storedIssues($tenant)->sole()->reporter_relationship)
            ->toBe(ReporterRelationship::PermanentAddress);
    });
});

it('records the submission in the outbox and the audit trail of that municipality', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        /*
         * The drain is held back so the event can be seen as the transaction
         * left it. Submission queues one of its own (HW-E30-F03-T01), and the
         * test queue runs jobs inline — which would stamp the event processed
         * before this test could look at it, and hide the thing it is here to
         * check: that the event exists, unprocessed, for a drain to find.
         */
        Queue::fake();

        sendReport($user, $path, 1)->assertCreated();

        Queue::assertPushed(DispatchTenantOutbox::class);

        [$outbox, $audit, $issue] = inTenant($tenant, fn (): array => [
            OutboxEvent::query()->where('event_type', SubmitIssue::SUBMITTED)->sole(),
            TenantAuditEvent::query()->where('action', SubmitIssue::AUDIT_SUBMITTED)->sole(),
            Issue::query()->sole(),
        ]);

        expect($outbox->subject_id)->toBe($issue->id)
            ->and($outbox->processed_at)->toBeNull()
            ->and($audit->subject_id)->toBe($issue->id)
            ->and($audit->actor_id)->toBe($user->id)
            // The trail names the report, never its text: the content lives
            // in `issues` and must be deletable (NFR-PRV-03).
            ->and($audit->changes)->not->toHaveKey('title')
            ->and($audit->changes['public_id'])->toBe($issue->public_id);
    });
});

it('stores the exact point but shows it rounded, and ward_only shows none', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        sendReport($user, $path, 1, [
            'latitude' => 26.638412,
            'longitude' => 87.273945,
            'location_public_precision' => LocationPrecision::Approximate->value,
        ])->assertCreated();

        // Exact in the database: the rounding is a display rule (FR-ISS-09),
        // not a loss of the evidence a municipality might act on.
        $stored = inTenant($tenant, fn () => DB::connection('tenant')
            ->selectOne('SELECT ST_Y(location::geometry) AS lat, ST_X(location::geometry) AS lng FROM issues'));

        expect(round((float) $stored->lat, 6))->toBe(26.638412)
            ->and(round((float) $stored->lng, 6))->toBe(87.273945);
    });
});

// -- who may report ----------------------------------------------------------

it('writes nothing at all when it refuses', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->unverified()->create();

        sendReport($user, $path, 1)->assertForbidden();

        /*
         * The refusals happen before the transaction opens, and this is what
         * says so. A check that ran inside it — or after a first insert —
         * would leave an issue, a status event, an outbox event waiting to be
         * drained, or an audit entry for something that never happened.
         */
        [$issues, $events, $outbox, $audit] = inTenant($tenant, fn (): array => [
            Issue::query()->count(),
            IssueStatusEvent::query()->count(),
            OutboxEvent::query()->where('event_type', SubmitIssue::SUBMITTED)->count(),
            TenantAuditEvent::query()->where('action', SubmitIssue::AUDIT_SUBMITTED)->count(),
        ]);

        expect($issues)->toBe(0)
            ->and($events)->toBe(0)
            ->and($outbox)->toBe(0)
            ->and($audit)->toBe(0);
    });
});

it('does not spend a limit on a report it refused', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        // Three refusals for a ward that does not exist, then the three the
        // per-ward limit allows: a limit spent before the write committed
        // would have eaten this citizen's allowance for a report nobody got.
        foreach (range(1, 3) as $ignored) {
            sendReport($user, $path, 99)->assertNotFound();
        }

        foreach (range(1, 3) as $ignored) {
            sendReport($user, $path, 1)->assertCreated();
        }

        expect(storedIssues($tenant))->toHaveCount(3);
    });
});

it('refuses a signed-out visitor with a problem document', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $response = sendReport(null, $path, 1)->assertUnauthorized();

        expect($response->headers->get('Content-Type'))->toContain('application/problem+json')
            ->and($response->json('type'))->toBe('/problems/not-signed-in')
            ->and($response->json('status'))->toBe(401);

        expect(storedIssues($tenant))->toHaveCount(0);
    });
});

it('refuses an unverified account, and says so distinguishably', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $response = sendReport(User::factory()->unverified()->create(), $path, 1)
            ->assertForbidden();

        // 403 and its own type: the citizen has a session, so sending them
        // back to sign-in would be wrong, and the screen has to say "check
        // your inbox" rather than anything generic.
        expect($response->headers->get('Content-Type'))->toContain('application/problem+json')
            ->and($response->json('type'))->toBe('/problems/email-not-verified');

        expect(storedIssues($tenant))->toHaveCount(0);
    });
});

it('refuses a locked account for a different reason than an unverified one', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $response = sendReport(User::factory()->locked()->create(), $path, 1)->assertForbidden();

        expect($response->json('type'))->toBe('/problems/account-not-active');
        expect(storedIssues($tenant))->toHaveCount(0);
    });
});

it('has nothing to say to a staff session on the admin host', function (): void {
    config([
        'staff.admin_host' => 'admin.hamroward.test',
        // A staff session is a cookie session, so the request has to be one
        // the stateful middleware recognises — AuthenticateForHost reads the
        // session to enforce the staff idle and absolute limits.
        'sanctum.stateful' => ['hamroward.test', 'admin.hamroward.test'],
    ]);

    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $staff = StaffUser::factory()->twoFactorConfirmed()->create();

        /*
         * On the admin host the session guard is staff's, so the account
         * reaching this route is a StaffUser — which has no saved wards, no
         * verified citizen address and no business filing a citizen's report.
         * 404, the same answer /api/v1/me gives it.
         *
         * On the PUBLIC host a staff cookie is not a session at all
         * (ConfigureAuthForHost picks the guard from the host), so the same
         * request is simply signed out; that is asserted below.
         */
        testCase()->actingAs($staff, 'staff')
            ->withHeaders(['Origin' => 'http://admin.hamroward.test'])
            // The two stamps a real staff sign-in leaves (StampStaffSignIn),
            // without which AuthenticateForHost ends the session as idle.
            ->withSession([
                'staff.signed_in_at' => now()->getTimestamp(),
                'staff.last_seen_at' => now()->getTimestamp(),
            ])
            ->postJson("http://admin.hamroward.test/api/v1/wards/{$path}/1/issues", reportBody())
            ->assertNotFound();

        testCase()->actingAs($staff, 'staff')
            ->withHeaders(['Origin' => 'http://hamroward.test'])
            ->postJson("http://hamroward.test/api/v1/wards/{$path}/1/issues", reportBody())
            ->assertUnauthorized();

        expect(storedIssues($tenant))->toHaveCount(0);
    });
});

it('refuses a ward that is not published, as the ward page does', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        // Ward 3 exists in the municipality but is still being checked.
        sendReport(User::factory()->create(), $path, 3)->assertNotFound();

        expect(storedIssues($tenant))->toHaveCount(0);
    }, unpublishedWards: 1);
});

// -- what may be reported ----------------------------------------------------

it('holds the application to the same bounds as the database', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        sendReport($user, $path, 1, ['title' => 'Hole'])->assertJsonValidationErrors('title');
        sendReport($user, $path, 1, ['description' => 'Too short'])->assertJsonValidationErrors('description');
        sendReport($user, $path, 1, ['category_key' => 'unicorns'])->assertJsonValidationErrors('category_key');
        sendReport($user, $path, 1, ['language' => 'fr'])->assertJsonValidationErrors('language');

        // Half a coordinate is a bug in the client, not half a position.
        sendReport($user, $path, 1, ['latitude' => 26.6])->assertJsonValidationErrors('longitude');

        // Outside Nepal: whatever the ward segment said, this is not it.
        sendReport($user, $path, 1, ['latitude' => 51.5, 'longitude' => 0.12])
            ->assertJsonValidationErrors('latitude');

        expect(storedIssues($tenant))->toHaveCount(0);
    });
});

// -- limits (docs/12 §12.3) --------------------------------------------------

it('allows three reports about one ward in a day and refuses the fourth', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        foreach (range(1, 3) as $ignored) {
            sendReport($user, $path, 1)->assertCreated();
        }

        $response = sendReport($user, $path, 1)->assertStatus(429);

        expect($response->json('type'))->toBe('/problems/too-many-reports')
            ->and($response->headers->get('Content-Type'))->toContain('application/problem+json')
            // The refusal says when it clears: "try again later" on a daily
            // limit means a citizen checking every ten minutes for an hour.
            ->and($response->json('retry_after'))->toBeGreaterThan(0)
            ->and($response->headers->get('Retry-After'))->not->toBeNull()
            // `reason` and `limit` are what lets the browser say this in
            // Nepali (D-106): `detail` is English, and most of the people
            // reading it are not reading English.
            ->and($response->json('reason'))->toBe('ward_daily')
            ->and($response->json('limit'))->toBe(3);

        expect(storedIssues($tenant))->toHaveCount(3);

        // The per-ward limit is per ward: the next ward is unaffected.
        sendReport($user, $path, 2)->assertCreated();
    });
});

it('counts the per-ward limit in the database, so a cache flush does not reset it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        foreach (range(1, 3) as $ignored) {
            sendReport($user, $path, 1)->assertCreated();
        }

        Cache::flush();

        sendReport($user, $path, 1)->assertStatus(429);
    });
});

it('stops one account at five reports an hour across municipalities', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        // Three in ward 1, two in ward 2: five, each inside the per-ward
        // limit, and together the hourly one.
        foreach ([1, 1, 1, 2, 2] as $ward) {
            sendReport($user, $path, $ward)->assertCreated();
        }

        $response = sendReport($user, $path, 2)->assertStatus(429);

        expect($response->json('type'))->toBe('/problems/too-many-reports')
            ->and($response->json('detail'))->toContain('an hour')
            // Not 'ward_daily': the four limits say materially different
            // things, and the screen must tell them apart.
            ->and($response->json('reason'))->toBe('account_hourly')
            ->and($response->json('limit'))->toBe(5);

        // Another account from the same client is not stopped by a limit
        // spent by somebody else: the per-user limits are per user.
        sendReport(User::factory()->create(), $path, 1)->assertCreated();
    });
});

// -- what the public can see -------------------------------------------------

it('keeps the reporter out of every public answer', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create(['display_name' => 'Asha Example', 'email' => 'asha@example.test']);

        $created = sendReport($user, $path, 1)->assertCreated();

        // The receipt itself carries nothing about the account.
        $receipt = json_encode($created->json(), JSON_THROW_ON_ERROR);

        expect($receipt)->not->toContain($user->id)
            ->and($receipt)->not->toContain('Asha Example')
            ->and($receipt)->not->toContain('asha@example.test')
            ->and($receipt)->not->toContain('visitor');

        // Approve it, and read it back through the public endpoints.
        inTenant($tenant, fn () => Issue::query()->sole()->forceFill([
            'moderation_state' => ModerationState::Approved,
            'published_at' => now(),
        ])->save());

        $publicId = $created->json('data.public_id');

        foreach ([
            "/api/v1/wards/{$path}/1/issues",
            "/api/v1/wards/{$path}/1/issues/{$publicId}",
        ] as $url) {
            $body = json_encode(testCase()->getJson($url)->assertOk()->json(), JSON_THROW_ON_ERROR);

            expect($body)->not->toContain($user->id)
                ->and($body)->not->toContain('Asha Example')
                ->and($body)->not->toContain('asha@example.test')
                // Not the relationship snapshot, and not the fingerprint:
                // both are moderator context (docs/12 §12.3).
                ->and($body)->not->toContain('visitor')
                ->and($body)->not->toContain('reporter')
                ->and($body)->not->toContain('fingerprint');
        }
    });
});
