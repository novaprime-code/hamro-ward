<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\EraseAccountFromTenant;
use App\Modules\Accounts\Enums\UserStatus;
use App\Modules\Accounts\Enums\WardRelationship;
use App\Modules\Accounts\Jobs\EraseDeletedAccounts;
use App\Modules\Accounts\Models\AccountDeletionTenant;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Accounts\Models\UserWard;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\ModerationQueue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| Leaving the platform (HW-E30-F03-T03; FR-ACC-07, docs/12 §15). Acceptance
| criteria, in the backlog's words:
|   - Behaviour per 12 §15; tests cover two tenants
|   - Hard delete after 7 days by scheduler
|
| §15 itself: status becomes deleted_pending, pending reports are withdrawn,
| reporter links are nulled in all tenants via outbox, sessions are revoked,
| and the row is hard-deleted after seven days.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/** Two live municipalities, which is what "all tenants" needs to mean anything. */
function withTwoMunicipalities(Closure $test): void
{
    withTenantDatabase(function (Tenant $alpha) use ($test): void {
        withTenantDatabase(function (Tenant $beta) use ($alpha, $test): void {
            publishAncestorsOf($alpha);
            publishAncestorsOf($beta);

            $test($alpha, $beta);
        }, tenantWithPublishedWards());
    }, tenantWithPublishedWards());
}

/** Runs the drain the way the schedule does. */
function eraseAccounts(): void
{
    app(EraseDeletedAccounts::class)->handle(
        app(TenantManager::class),
        app(EraseAccountFromTenant::class),
    );
}

/** @return array<string, mixed>|null */
function issueAsStored(Tenant $tenant, Issue $issue): ?array
{
    return inTenant($tenant, function () use ($issue): ?array {
        $row = Issue::query()->whereKey($issue->id)->first();

        if ($row === null) {
            return null;
        }

        return [
            'reporter_user_id' => $row->reporter_user_id,
            'moderation_state' => $row->moderation_state->value,
            'title' => $row->title,
            'description' => $row->description,
        ];
    });
}

function decideOn(Tenant $tenant, Issue $issue): void
{
    inTenant($tenant, function () use ($issue): void {
        $item = ModerationItem::query()->create([
            'subject_type' => ModerationSubject::Issue,
            'subject_id' => $issue->id,
            'queue' => ModerationQueue::Issues,
            'state' => ModerationState::Pending,
            'due_at' => now()->addDay(),
        ]);

        ModerationDecision::query()->create([
            'moderation_item_id' => $item->id,
            'decision' => ModerationDecisionType::RequestSecondApproval,
            'proposes' => ModerationDecisionType::Approve,
            'actor_staff_id' => StaffUser::factory()->create()->id,
        ]);
    });
}

// ---- Asking to leave -------------------------------------------------------

it('will not delete an account without the password', function (): void {
    $citizen = User::factory()->create();

    testCase()->actingAs($citizen)->deleteJson('/api/v1/me')->assertStatus(422);

    expect($citizen->refresh()->status)->toBe(UserStatus::Active);
});

it('will not delete an account on the wrong password, and stops a guessing run', function (): void {
    $citizen = User::factory()->create(['password' => 'correct-horse-battery']);

    /*
     * The attacker already holds the session — that is the threat this
     * endpoint faces. Without a limit it would tell them the password one
     * guess at a time, and the reward for guessing is destroying the account.
     */
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        testCase()->actingAs($citizen)
            ->deleteJson('/api/v1/me', ['password' => "wrong-{$attempt}"])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'password_incorrect');
    }

    testCase()->actingAs($citizen)
        ->deleteJson('/api/v1/me', ['password' => 'wrong-6'])
        ->assertStatus(429)
        ->assertJsonPath('reason', 'too_many_attempts');

    // And the correct password does not get through either, while the limit
    // holds: the counter is on the account, not on the guess.
    testCase()->actingAs($citizen)
        ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
        ->assertStatus(429);

    expect($citizen->refresh()->status)->toBe(UserStatus::Active);
});

it('turns a signed-out request away', function (): void {
    testCase()->deleteJson('/api/v1/me', ['password' => 'anything'])->assertStatus(401);
});

it('is not the staff account\'s business', function (): void {
    withAdminHost();

    asStaff(operatorAdmin(), 'DELETE', '/me', ['password' => 'x'])->assertStatus(404);
});

// ---- What happens in central, before the response --------------------------

it('stops the account working, revokes its sessions and takes its saved wards', function (): void {
    Queue::fake();

    [$ward] = wardsForAccount();
    $citizen = User::factory()->create(['password' => 'correct-horse-battery']);

    UserWard::query()->create([
        'user_id' => $citizen->id,
        'ward_id' => $ward->id,
        'relationship' => WardRelationship::PermanentAddress,
        'is_primary' => true,
    ]);

    // A session row for this account, as the database driver writes one.
    DB::connection(config('tenancy.central_connection'))->table('sessions')->insert([
        'id' => 'session-to-revoke',
        'user_id' => $citizen->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => 'x',
        'last_activity' => now()->timestamp,
    ]);

    DB::connection(config('tenancy.central_connection'))->table('password_reset_tokens')->insert([
        'email' => $citizen->email,
        'token' => 'reset-token',
        'created_at' => now(),
    ]);

    $response = testCase()->actingAs($citizen)
        ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
        ->assertStatus(202)
        ->assertJsonPath('data.status', 'deleted_pending');

    expect($response->json('data.completes_after'))->not->toBeNull();

    $citizen->refresh();

    expect($citizen->status)->toBe(UserStatus::DeletedPending)
        ->and($citizen->deletion_requested_at)->not->toBeNull()
        ->and($citizen->remember_token)->toBeNull()
        ->and(UserWard::query()->where('user_id', $citizen->id)->count())->toBe(0)
        ->and(DB::connection(config('tenancy.central_connection'))->table('sessions')
            ->where('user_id', $citizen->id)->count())->toBe(0)
        ->and(DB::connection(config('tenancy.central_connection'))->table('password_reset_tokens')
            ->where('email', $citizen->email)->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'account.deletion_requested')
            ->where('subject_id', $citizen->id)->count())->toBe(1);
});

it('answers a second ask with the same yes rather than starting again', function (): void {
    Queue::fake();

    $citizen = User::factory()->create(['password' => 'correct-horse-battery']);

    testCase()->actingAs($citizen)
        ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
        ->assertStatus(202);

    $first = $citizen->refresh()->deletion_requested_at;

    /*
     * No password this time, and it still succeeds: a worried person asking
     * twice should be told it is already happening, not shown a validation
     * error about a field they cannot see.
     */
    testCase()->actingAs($citizen)->deleteJson('/api/v1/me')
        ->assertStatus(202)
        ->assertJsonPath('data.status', 'deleted_pending');

    expect($citizen->refresh()->deletion_requested_at?->toAtomString())->toBe($first?->toAtomString());
});

// ---- Reaching every municipality -------------------------------------------

it('withdraws what nobody has ruled on and unlinks what has been published, in both municipalities', function (): void {
    withTwoMunicipalities(function (Tenant $alpha, Tenant $beta): void {
        $citizen = User::factory()->create(['password' => 'correct-horse-battery']);
        $other = User::factory()->create();

        $pending = reportBy($alpha, $citizen, ['title' => 'Nobody has looked at this yet']);
        $published = reportBy($beta, $citizen, [
            'title' => 'Approved in beta',
            'moderation_state' => ModerationState::Approved,
            'published_at' => now(),
        ]);
        $someoneElses = reportBy($beta, $other, ['title' => 'Not their report']);

        drain($alpha);
        drain($beta);

        expect(UserIssueIndexEntry::query()->where('user_id', $citizen->id)->count())->toBe(2);

        testCase()->actingAs($citizen)
            ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
            ->assertStatus(202);

        // Every municipality was asked, and each has reported back.
        expect(AccountDeletionTenant::query()->where('user_id', $citizen->id)->count())->toBe(2)
            ->and(AccountDeletionTenant::query()->where('user_id', $citizen->id)->whereNull('completed_at')->count())->toBe(0);

        /*
         * Nobody had ruled on the alpha report, so everything the citizen
         * wrote is gone. The row cannot be: its timeline is append-only and
         * the foreign key restricts, so the report is emptied in place and
         * archived (D-079).
         */
        expect(issueAsStored($alpha, $pending))->toMatchArray([
            'reporter_user_id' => null,
            'moderation_state' => 'archived',
        ])->and(issueAsStored($alpha, $pending)['title'])->not->toBe('Nobody has looked at this yet');

        // The published one stays as an anonymous community report (§15).
        expect(issueAsStored($beta, $published))->toMatchArray([
            'reporter_user_id' => null,
            'moderation_state' => 'approved',
            'title' => 'Approved in beta',
        ]);

        // And somebody else's report in the same municipality is untouched.
        expect(issueAsStored($beta, $someoneElses))->toMatchArray(['reporter_user_id' => $other->id]);

        // Central's copy of their reports went with the request itself.
        expect(UserIssueIndexEntry::query()->where('user_id', $citizen->id)->count())->toBe(0);

        // Each municipality recorded what it did, including the one that had
        // only an unlink to do.
        foreach ([$alpha, $beta] as $tenant) {
            expect(inTenant($tenant, fn () => TenantAuditEvent::query()
                ->where('action', 'account.erased')->where('subject_id', $citizen->id)->count()))->toBe(1);
        }
    });
});

it('archives a report a moderator has already ruled on rather than destroying the decision', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create(['password' => 'correct-horse-battery']);
        $issue = reportBy($tenant, $citizen);

        // One moderator has proposed approval; the second has yet to confirm.
        decideOn($tenant, $issue);

        testCase()->actingAs($citizen)
            ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
            ->assertStatus(202);

        /*
         * The row survives, because moderation_decisions restricts deleting
         * its item on purpose: a decision is the record that a person with a
         * name made a judgement, and a citizen leaving does not unmake it.
         * What must not survive is the link to them, or its place in the
         * queue.
         */
        expect(issueAsStored($tenant, $issue))->toMatchArray([
            'reporter_user_id' => null,
            'moderation_state' => 'archived',
            'title' => 'Blocked drain by the school',
        ])->and(inTenant($tenant, fn () => ModerationItem::query()
            ->where('subject_id', $issue->id)->sole()->state->value))->toBe('archived');
    });
});

it('is safe to run twice', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create(['password' => 'correct-horse-battery']);
        reportBy($tenant, $citizen);

        testCase()->actingAs($citizen)
            ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
            ->assertStatus(202);

        // Pretend the stamp was lost between the municipality committing and
        // the ledger being written — the crash the ledger exists for.
        AccountDeletionTenant::query()->where('user_id', $citizen->id)->update(['completed_at' => null]);

        eraseAccounts();

        expect(AccountDeletionTenant::query()->where('user_id', $citizen->id)->whereNull('completed_at')->count())->toBe(0)
            ->and(inTenant($tenant, fn () => Issue::query()->whereNotNull('reporter_user_id')->count()))->toBe(0);
    });
});

it('does not let one unreachable municipality hold up the others', function (): void {
    withLiveMunicipality(function (Tenant $live): void {
        // A municipality whose database does not exist: onboarding half done,
        // or simply down at this moment.
        $down = Tenant::factory()->create(['database_name' => 'hw_t_nonexistent_'.bin2hex(random_bytes(4))]);

        $citizen = User::factory()->create(['password' => 'correct-horse-battery']);
        $issue = reportBy($live, $citizen);

        testCase()->actingAs($citizen)
            ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
            ->assertStatus(202);

        $rows = AccountDeletionTenant::query()->where('user_id', $citizen->id)->get()->keyBy('tenant_id');

        expect($rows[$live->id]->completed_at)->not->toBeNull()
            ->and($rows[$down->id]->completed_at)->toBeNull()
            ->and($rows[$down->id]->attempts)->toBe(1)
            ->and($rows[$down->id]->last_error)->not->toBeNull()
            ->and($rows[$down->id]->last_error)->not->toContain($citizen->email);

        // The reachable one still did its work.
        expect(issueAsStored($live, $issue))->toMatchArray([
            'reporter_user_id' => null,
            'moderation_state' => 'archived',
        ]);
    });
});

// ---- The seven days --------------------------------------------------------

it('does not purge an account before its seven days are up', function (): void {
    Queue::fake();

    $citizen = User::factory()->create(['password' => 'correct-horse-battery']);

    testCase()->actingAs($citizen)
        ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
        ->assertStatus(202);

    testCase()->artisan('hw:accounts:purge')->expectsOutput('No account is due.')->assertSuccessful();

    expect(User::query()->whereKey($citizen->id)->exists())->toBeTrue();
});

it('purges an account once every municipality has finished and the clock is up', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create(['password' => 'correct-horse-battery']);
        reportBy($tenant, $citizen);

        testCase()->actingAs($citizen)
            ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
            ->assertStatus(202);

        $citizen->forceFill(['deletion_requested_at' => now()->subDays(8)])->save();

        testCase()->artisan('hw:accounts:purge')->assertSuccessful();

        expect(User::query()->whereKey($citizen->id)->exists())->toBeFalse()
            ->and(AccountDeletionTenant::query()->where('user_id', $citizen->id)->count())->toBe(0)
            ->and(AuditEvent::query()->where('action', 'account.purged')
                ->where('subject_id', $citizen->id)->count())->toBe(1);
    });
});

it('refuses to purge while a municipality has not reported back', function (): void {
    Queue::fake();

    $tenant = Tenant::factory()->create();
    $citizen = User::factory()->create(['password' => 'correct-horse-battery']);

    testCase()->actingAs($citizen)
        ->deleteJson('/api/v1/me', ['password' => 'correct-horse-battery'])
        ->assertStatus(202);

    $citizen->forceFill(['deletion_requested_at' => now()->subDays(8)])->save();

    /*
     * The row is the only record of whose reports still carry a reporter id.
     * Deleting the account now would turn a slow deletion into a permanent
     * leak, so the command says so and leaves it.
     */
    testCase()->artisan('hw:accounts:purge')->assertSuccessful();

    expect(User::query()->whereKey($citizen->id)->exists())->toBeTrue()
        ->and(AccountDeletionTenant::query()->where('tenant_id', $tenant->id)
            ->whereNull('completed_at')->count())->toBe(1);
});

// ---- Taking the data with you ----------------------------------------------

it('exports the profile, the saved wards and every report', function (): void {
    withTwoMunicipalities(function (Tenant $alpha, Tenant $beta): void {
        [$ward] = wardsForAccount();
        $citizen = User::factory()->create(['display_name' => 'Asha Gurung']);

        UserWard::query()->create([
            'user_id' => $citizen->id,
            'ward_id' => $ward->id,
            'relationship' => WardRelationship::PermanentAddress,
            'is_primary' => true,
        ]);

        reportBy($alpha, $citizen, ['title' => 'Filed in alpha']);
        reportBy($beta, $citizen, ['title' => 'Filed in beta']);

        drain($alpha);
        drain($beta);

        $response = testCase()->actingAs($citizen)->getJson('/api/v1/me/export')->assertOk();

        $response->assertHeader('Content-Disposition', 'attachment; filename="hamro-ward-account.json"');

        expect($response->json('profile.display_name'))->toBe('Asha Gurung')
            ->and($response->json('profile.email'))->toBe($citizen->email)
            ->and($response->json('saved_wards'))->toHaveCount(1)
            ->and(array_column((array) $response->json('reports'), 'title'))
            ->toEqualCanonicalizing(['Filed in alpha', 'Filed in beta']);
    });
});

it('exports nobody else\'s reports', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $citizen = User::factory()->create();
        $other = User::factory()->create();

        reportBy($tenant, $citizen, ['title' => 'My own report']);
        reportBy($tenant, $other, ['title' => 'Somebody else\'s report']);

        drain($tenant);

        $response = testCase()->actingAs($citizen)->getJson('/api/v1/me/export')->assertOk();

        expect(array_column((array) $response->json('reports'), 'title'))->toBe(['My own report']);
    });
});

it('turns a signed-out export away', function (): void {
    testCase()->getJson('/api/v1/me/export')->assertStatus(401);
});
