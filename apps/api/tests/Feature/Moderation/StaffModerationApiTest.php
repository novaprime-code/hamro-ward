<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\GrantTenantRole;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
| The staff moderation API (HW-E14-F01-T03; FR-MOD-01..06, FR-AUD-03,
| FR-ISS-08).
|
| Every test runs against a live municipality over HTTP on the admin host,
| because what is being tested is the whole path — the host, the session, the
| membership check, the tenant switch and the rules — and each of those has
| been a real bug at some point in this project.
*/

beforeEach(function (): void {
    withAdminHost();
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/** A member of staff holding one role in one municipality, declaration and all. */
function moderatorOf(Tenant $tenant, TenantRole $role = TenantRole::Moderator, bool $affiliated = false): StaffUser
{
    $admin = operatorAdmin();
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();

    app(DeclareAffiliation::class)->handle(
        $staff,
        $affiliated,
        $affiliated ? ['party_id' => (string) Str::uuid()] : null,
    );

    app(GrantTenantRole::class)->handle($admin, $staff, $tenant, $role);

    return $staff;
}

/**
 * A report in the queue, with the item its submission created.
 *
 * @return array{0: Issue, 1: ModerationItem}
 */
function reportInQueue(Tenant $tenant, string $path, int $ward = 1): array
{
    sendReport(User::factory()->create(), $path, $ward)->assertCreated();

    return inTenant($tenant, fn (): array => [
        Issue::query()->latest('submitted_at')->firstOrFail(),
        ModerationItem::query()->latest('created_at')->firstOrFail(),
    ]);
}

function queueUrl(Tenant $tenant, string $suffix = ''): string
{
    return "/staff/tenants/{$tenant->tenant_key}/moderation/items{$suffix}";
}

// -- who may look at a queue at all ------------------------------------------

it('serves a municipality queue to anybody with a role there', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        reportInQueue($tenant, $path);

        // Every role reads: a verifier noticing a backlog is how a small team
        // copes, and the queue carries no citizen's identity for them to see.
        foreach ([TenantRole::Moderator, TenantRole::Verifier, TenantRole::DataEditor, TenantRole::Viewer] as $role) {
            $response = asStaff(moderatorOf($tenant, $role), 'get', queueUrl($tenant))->assertOk();

            expect($response->json('data'))->toHaveCount(1)
                ->and($response->headers->get('Cache-Control'))->toContain('no-store');
        }
    });
});

it('answers 404 to staff of another municipality, so one cannot map the other', function (): void {
    withLiveMunicipality(function (Tenant $koshara, string $path): void {
        reportInQueue($koshara, $path);
        $outsider = StaffUser::factory()->twoFactorConfirmed()->create();
        app(DeclareAffiliation::class)->handle($outsider, false);

        /*
         * 404, not 403. A member of staff of one municipality probing
         * another's queue must not learn that it has one — "forbidden" is
         * itself an answer (StaffTenantPolicy).
         */
        asStaff($outsider, 'get', queueUrl($koshara))->assertNotFound();
    });
});

it('answers 404 for a municipality that does not exist', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        asStaff(operatorAdmin(), 'get', '/staff/tenants/deadbeef/moderation/items')->assertNotFound();
    });
});

it('is not served on the public host at all', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $staff = moderatorOf($tenant);

        $base = rtrim((string) config('app.url'), '/');

        $this->actingAs($staff, 'staff')
            ->getJson($base.'/api/v1'.queueUrl($tenant))
            ->assertNotFound();
    });
});

// -- the queue itself --------------------------------------------------------

it('lists open work with its age against the target, and the header numbers', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = reportInQueue($tenant, $path);

        $response = asStaff(moderatorOf($tenant), 'get', queueUrl($tenant))->assertOk();

        expect($response->json('data.0.id'))->toBe($item->id)
            ->and($response->json('data.0.state'))->toBe('pending')
            ->and($response->json('data.0.overdue'))->toBeFalse()
            ->and($response->json('data.0.waiting_minutes'))->toBeGreaterThanOrEqual(0)
            ->and($response->json('data.0.due_at'))->not->toBeNull()
            ->and($response->json('meta.total'))->toBe(1)
            ->and($response->json('meta.summary.open'))->toBe(1)
            ->and($response->json('meta.summary.overdue'))->toBe(0)
            ->and($response->json('meta.summary.awaiting_confirmation'))->toBe(0);
    });
});

it('puts a headline on every row, and reads a whole page in a fixed number of queries', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue] = reportInQueue($tenant, $path, ward: 2);
        reportInQueue($tenant, $path, ward: 1);
        reportInQueue($tenant, $path, ward: 2);

        $moderator = moderatorOf($tenant);

        /*
         * Counted with a listener rather than with enableQueryLog(): tenancy
         * reopens the tenant connection while the request is handled, and a
         * fresh connection starts with an empty log — which would make this
         * assertion pass by counting nothing at all.
         */
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if ($query->connectionName === 'tenant') {
                $queries++;
            }
        });

        $response = asStaff($moderator, 'get', queueUrl($tenant))->assertOk();

        // A row says what it is about: a queue of rows reading "issue" three
        // times over is a queue nobody can triage (09 §6).
        $titles = array_column($response->json('data'), 'title');

        expect($response->json('data'))->toHaveCount(3)
            ->and($titles)->toContain($issue->title)
            ->and(array_filter($titles))->toHaveCount(3)
            ->and(array_column($response->json('data'), 'ward_number'))->toEqualCanonicalizing([2, 1, 2])
            ->and($response->json('data.0.category'))->not->toBeNull();

        /*
         * And the page costs the same whatever its length. A ceiling would rot
         * — any number large enough to pass today passes an N+1 tomorrow — so
         * this asks the question directly: twice the rows, the same queries.
         */
        $threeRows = $queries;

        reportInQueue($tenant, $path, ward: 1);
        reportInQueue($tenant, $path, ward: 2);
        reportInQueue($tenant, $path, ward: 1);

        $queries = 0;
        $longer = asStaff($moderator, 'get', queueUrl($tenant))->assertOk();

        expect($longer->json('data'))->toHaveCount(6)
            ->and(array_filter(array_column($longer->json('data'), 'title')))->toHaveCount(6)
            ->and($queries)->toBe($threeRows);
    });
});

it('keeps decided work out of the queue unless it is asked for', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);

        asStaff($moderator, 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'reject',
            'reason_code' => 'spam',
        ])->assertCreated();

        // The default is the work, not the archive.
        expect(asStaff($moderator, 'get', queueUrl($tenant))->json('data'))->toHaveCount(0);

        $asked = asStaff($moderator, 'get', queueUrl($tenant).'?state[]=rejected')->assertOk();

        expect($asked->json('data'))->toHaveCount(1)
            ->and($asked->json('data.0.state'))->toBe('rejected');
    });
});

it('filters by ward, and a ward it does not have matches nothing', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        reportInQueue($tenant, $path, ward: 1);
        reportInQueue($tenant, $path, ward: 2);
        $moderator = moderatorOf($tenant);

        expect(asStaff($moderator, 'get', queueUrl($tenant).'?ward=1')->json('data'))->toHaveCount(1)
            ->and(asStaff($moderator, 'get', queueUrl($tenant).'?ward=2')->json('data'))->toHaveCount(1)
            // Not "every ward", which is what ignoring an unknown filter would do.
            ->and(asStaff($moderator, 'get', queueUrl($tenant).'?ward=9')->json('data'))->toHaveCount(0);
    });
});

it('shows what is overdue once the target has passed', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);

        $this->travel(26)->hours();

        $response = asStaff($moderator, 'get', queueUrl($tenant).'?overdue=1')->assertOk();

        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.overdue'))->toBeTrue()
            ->and($response->json('data.0.overdue_minutes'))->toBeGreaterThan(0)
            ->and($response->json('meta.summary.overdue'))->toBe(1);
    });
});

// -- one item ----------------------------------------------------------------

it('shows the report, its history and what this moderator may do', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);

        $response = asStaff(moderatorOf($tenant), 'get', queueUrl($tenant, "/{$item->id}"))->assertOk();

        expect($response->json('data.subject.public_id'))->toBe($issue->public_id)
            ->and($response->json('data.subject.title'))->toBe($issue->title)
            ->and($response->json('data.subject.ward.number'))->toBe(1)
            ->and($response->json('data.decisions'))->toHaveCount(0)
            ->and($response->json('data.authority.may_decide'))->toBeTrue()
            ->and($response->json('data.authority.needs_confirmation'))->toBeFalse()
            ->and($response->json('data.available_decisions'))->toContain('approve', 'reject');
    });
});

it('never tells a moderator who reported something', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();
        sendReport($user, $path, 1)->assertCreated();

        $item = inTenant($tenant, fn () => ModerationItem::query()->firstOrFail());

        $response = asStaff(moderatorOf($tenant), 'get', queueUrl($tenant, "/{$item->id}"))->assertOk();

        /*
         * docs/12 §12.3: identity is not shown to moderators by default. The
         * decision turns on the text, the category and the place; knowing who
         * sent it can only change it in ways this project does not want. The
         * abuse case is answered by the rate limits, which need no moderator.
         */
        $body = $response->getContent();

        expect($body)->not->toContain($user->id)
            ->and($body)->not->toContain($user->email)
            ->and($response->json('data.subject.reporter'))->toBeNull()
            ->and($response->json('data.subject'))->not->toHaveKey('reporter_user_id')
            ->and($response->json('data.subject'))->not->toHaveKey('client_fingerprint');
    });
});

// -- deciding ----------------------------------------------------------------

it('publishes a report when a moderator approves it, and says so in the answer', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);

        $response = asStaff(moderatorOf($tenant), 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'approve',
        ])->assertCreated();

        expect($response->json('data.decision.decision'))->toBe('approve')
            ->and($response->json('data.item.state'))->toBe('approved')
            ->and($response->json('data.item.subject.moderation_state'))->toBe('approved');

        inTenant($tenant, function () use ($issue): void {
            expect($issue->refresh()->moderation_state)->toBe(ModerationState::Approved)
                ->and($issue->published_at)->not->toBeNull();
        });
    });
});

it('refuses a verifier the decision a moderator may take', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = reportInQueue($tenant, $path);

        // The roles are not a hierarchy (docs/12 §11.5): a verifier decides
        // what is true about a person, not what the public sees.
        asStaff(moderatorOf($tenant, TenantRole::Verifier), 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'approve',
        ])->assertForbidden();
    });
});

it('answers a refusal with no reason as problem+json, not a bare 422', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = reportInQueue($tenant, $path);

        $response = asStaff(moderatorOf($tenant), 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'reject',
        ])->assertStatus(422);

        expect($response->headers->get('Content-Type'))->toContain('application/problem+json')
            ->and($response->json('type'))->toBe('/problems/reason-code-required');
    });
});

it('sends an affiliated moderator down the two-person path, over HTTP', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);
        $affiliated = moderatorOf($tenant, affiliated: true);
        $other = moderatorOf($tenant);

        $refused = asStaff($affiliated, 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'approve',
        ])->assertStatus(409);

        expect($refused->json('type'))->toBe('/problems/needs-second-approval')
            ->and($refused->json('propose_instead_of'))->toBe('approve');

        $proposed = asStaff($affiliated, 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'request_second_approval',
            'proposes' => 'approve',
        ])->assertCreated();

        // The same moderator is told at once that the buttons have changed.
        expect($proposed->json('data.item.authority.awaiting_confirmation'))->toBeTrue()
            ->and($proposed->json('data.item.authority.proposed'))->toBe('approve')
            ->and($proposed->json('data.item.authority.proposed_by_me'))->toBeTrue()
            ->and($proposed->json('data.item.authority.may_confirm'))->toBeFalse()
            ->and($proposed->json('data.item.state'))->toBe('pending');

        $detail = asStaff($other, 'get', queueUrl($tenant, "/{$item->id}"))->assertOk();

        expect($detail->json('data.authority.may_confirm'))->toBeTrue()
            ->and($detail->json('data.available_decisions'))->toContain('confirm', 'decline_confirmation');

        asStaff($other, 'post', queueUrl($tenant, "/{$item->id}/decisions"), ['decision' => 'confirm'])
            ->assertCreated();

        inTenant($tenant, fn () => expect($issue->refresh()->moderation_state)->toBe(ModerationState::Approved));
    });
});

it('tells a recused moderator so, and offers them nothing', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);

        asStaff($moderator, 'post', '/staff/me/recusals', [
            'scope' => 'admin_unit',
            'scope_id' => $issue->ward_id,
            'reason' => 'My brother-in-law chairs this ward.',
        ])->assertCreated();

        $detail = asStaff($moderator, 'get', queueUrl($tenant, "/{$item->id}"))->assertOk();

        expect($detail->json('data.authority.recused'))->toBeTrue()
            ->and($detail->json('data.authority.may_decide'))->toBeFalse()
            ->and($detail->json('data.available_decisions'))->toBe([]);

        $refused = asStaff($moderator, 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'approve',
        ])->assertStatus(409);

        expect($refused->json('type'))->toBe('/problems/moderator-recused');
    });
});

// -- assignment --------------------------------------------------------------

it('lets a moderator take an item and put it back, and refuses taking somebody elses', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = reportInQueue($tenant, $path);
        $first = moderatorOf($tenant);
        $second = moderatorOf($tenant);

        $taken = asStaff($first, 'put', queueUrl($tenant, "/{$item->id}/assignment"))->assertOk();
        expect($taken->json('data.assigned_to'))->toBe($first->id);

        // Told while they can still pick a different one.
        asStaff($second, 'put', queueUrl($tenant, "/{$item->id}/assignment"))->assertStatus(409);
        asStaff($second, 'delete', queueUrl($tenant, "/{$item->id}/assignment"))->assertStatus(409);

        expect(asStaff($first, 'get', queueUrl($tenant).'?assignment=me')->json('data'))->toHaveCount(1)
            ->and(asStaff($second, 'get', queueUrl($tenant).'?assignment=me')->json('data'))->toHaveCount(0)
            ->and(asStaff($second, 'get', queueUrl($tenant).'?assignment=unassigned')->json('data'))->toHaveCount(0);

        $released = asStaff($first, 'delete', queueUrl($tenant, "/{$item->id}/assignment"))->assertOk();
        expect($released->json('data.assigned_to'))->toBeNull();

        expect(asStaff($second, 'get', queueUrl($tenant).'?assignment=unassigned')->json('data'))->toHaveCount(1);
    });
});

it('lets an operator admin free an item its holder has gone quiet on', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = reportInQueue($tenant, $path);
        $holder = moderatorOf($tenant);

        asStaff($holder, 'put', queueUrl($tenant, "/{$item->id}/assignment"))->assertOk();

        // The one case where somebody else's assignment is touched, and the
        // least invasive one: it only returns work to the pool.
        $released = asStaff(operatorAdmin(), 'delete', queueUrl($tenant, "/{$item->id}/assignment"))->assertOk();

        expect($released->json('data.assigned_to'))->toBeNull();
    });
});

// -- the report's own timeline ------------------------------------------------

it('moves an approved report along its timeline, with a bilingual note', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);

        asStaff($moderator, 'post', queueUrl($tenant, "/{$item->id}/decisions"), ['decision' => 'approve'])
            ->assertCreated();

        $response = asStaff($moderator, 'post', "/staff/tenants/{$tenant->tenant_key}/issues/{$issue->public_id}/status", [
            'status' => 'acknowledged',
            'note_ne' => 'वडा कार्यालयले जानकारी पाएको छ।',
            'note_en' => 'The ward office has been informed.',
        ])->assertCreated();

        expect($response->json('data.lifecycle_status'))->toBe('acknowledged')
            // The timeline starts where the report did, not at the first
            // thing a moderator happened to do.
            ->and($response->json('data.timeline.0.to_status'))->toBe('open')
            ->and($response->json('data.timeline.1.from_status'))->toBe('open')
            ->and($response->json('data.timeline.1.to_status'))->toBe('acknowledged')
            ->and($response->json('data.timeline.1.note.ne'))->toBe('वडा कार्यालयले जानकारी पाएको छ।');

        inTenant($tenant, fn () => expect($issue->refresh()->lifecycle_status)->toBe(LifecycleStatus::Acknowledged));
    });
});

it('records a problem that came back, because that is the fact worth showing', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);
        $status = "/staff/tenants/{$tenant->tenant_key}/issues/{$issue->public_id}/status";

        asStaff($moderator, 'post', queueUrl($tenant, "/{$item->id}/decisions"), ['decision' => 'approve'])
            ->assertCreated();

        asStaff($moderator, 'post', $status, ['status' => 'resolved'])->assertCreated();

        // Backwards is allowed on purpose: a municipality that called
        // something fixed and was wrong is the most important thing a public
        // timeline can say.
        $back = asStaff($moderator, 'post', $status, [
            'status' => 'in_progress',
            'note_en' => 'Reported again by residents; work reopened.',
        ])->assertCreated();

        expect($back->json('data.lifecycle_status'))->toBe('in_progress')
            ->and($back->json('data.timeline'))->toHaveCount(3);
    });
});

it('will not move the timeline of a report the public cannot see', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue] = reportInQueue($tenant, $path);

        $response = asStaff(moderatorOf($tenant), 'post', "/staff/tenants/{$tenant->tenant_key}/issues/{$issue->public_id}/status", [
            'status' => 'resolved',
        ])->assertStatus(409);

        /*
         * The refusal that matters most for a REJECTED report: marking one
         * resolved would be a municipality claiming credit for fixing
         * something it had refused to publish.
         */
        expect($response->json('type'))->toBe('/problems/lifecycle-needs-approval');
    });
});

it('refuses a step to the status the report is already at', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);

        asStaff($moderator, 'post', queueUrl($tenant, "/{$item->id}/decisions"), ['decision' => 'approve'])
            ->assertCreated();

        $response = asStaff($moderator, 'post', "/staff/tenants/{$tenant->tenant_key}/issues/{$issue->public_id}/status", [
            'status' => 'open',
        ])->assertStatus(409);

        expect($response->json('type'))->toBe('/problems/lifecycle-unchanged');
    });
});

it('reads a tracking code as a moderator would type it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);

        asStaff($moderator, 'post', queueUrl($tenant, "/{$item->id}/decisions"), ['decision' => 'approve'])
            ->assertCreated();

        // Crockford's look-alikes, off a phone call: O for 0, I and L for 1.
        $typed = str_replace(['0', '1'], ['O', 'I'], strtoupper($issue->public_id));

        asStaff($moderator, 'post', "/staff/tenants/{$tenant->tenant_key}/issues/{$typed}/status", [
            'status' => 'acknowledged',
        ])->assertCreated();
    });
});

// -- the trail ----------------------------------------------------------------

it('serves the municipality audit trail to every role, newest first', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);

        asStaff($moderator, 'post', queueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'reject',
            'reason_code' => 'personal_data',
            'note' => 'Contains a phone number.',
        ])->assertCreated();

        $audit = "/staff/tenants/{$tenant->tenant_key}/audit";

        // A trail only its keeper can read is a filing cabinet, not
        // accountability (FR-AUD-03).
        $response = asStaff(moderatorOf($tenant, TenantRole::Viewer), 'get', $audit)->assertOk();

        $actions = array_column($response->json('data'), 'action');

        expect($actions)->toContain('moderation.decided')
            ->and($actions)->toContain('issue.submitted')
            // Newest first: the question is almost always "what just happened".
            ->and($actions[0])->toBe('moderation.decided');

        /** @var array<string, mixed> $decided */
        $decided = $response->json('data.0');

        expect($decided['actor_id'])->toBe($moderator->id)
            ->and($decided['subject_id'])->toBe($issue->id)
            ->and($decided['changes']['reason_code'])->toBe('personal_data')
            // The note lives on the decision, not in a second append-only copy.
            ->and($decided['changes']['has_note'])->toBeTrue()
            ->and(json_encode($decided))->not->toContain('phone number');
    });
});

it('filters the trail and pages it by cursor', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = reportInQueue($tenant, $path);
        $moderator = moderatorOf($tenant);
        $audit = "/staff/tenants/{$tenant->tenant_key}/audit";

        asStaff($moderator, 'put', queueUrl($tenant, "/{$item->id}/assignment"))->assertOk();
        asStaff($moderator, 'delete', queueUrl($tenant, "/{$item->id}/assignment"))->assertOk();

        $assigned = asStaff($moderator, 'get', $audit.'?action=moderation.item.assigned')->assertOk();

        expect($assigned->json('data'))->toHaveCount(1)
            ->and($assigned->json('data.0.changes.after'))->toBe($moderator->id)
            ->and($assigned->json('meta.has_more'))->toBeFalse();

        $all = asStaff($moderator, 'get', $audit)->assertOk();
        $ids = array_column($all->json('data'), 'id');
        $descending = $ids;
        rsort($descending);

        // Newest first, and the cursor is the oldest id on the page — an
        // offset would repeat a row for every event written while somebody
        // reads page one of a table that only grows.
        expect($ids)->toBe($descending)
            ->and($all->json('meta.per_page'))->toBe(50);
    });
});

it('serves each municipality its own queue and none of the others', function (): void {
    /*
     * The assertion the isolation suite delegates here (STAFF_TENANT_ROUTES).
     * An operator admin has authority in BOTH municipalities, so a leak
     * cannot hide behind a membership check: if these endpoints read the
     * wrong database, this is where it shows.
     */
    withLiveMunicipality(function (Tenant $alpha, string $alphaPath): void {
        [$alphaIssue, $alphaItem] = reportInQueue($alpha, $alphaPath);

        withLiveMunicipality(function (Tenant $beta, string $betaPath) use ($alpha, $alphaIssue, $alphaItem): void {
            [$betaIssue, $betaItem] = reportInQueue($beta, $betaPath);
            $admin = operatorAdmin();

            $inAlpha = asStaff($admin, 'get', queueUrl($alpha))->assertOk();
            $inBeta = asStaff($admin, 'get', queueUrl($beta))->assertOk();

            expect(array_column($inAlpha->json('data'), 'id'))->toBe([$alphaItem->id])
                ->and(array_column($inBeta->json('data'), 'id'))->toBe([$betaItem->id]);

            // An item of one municipality is not found through the other's
            // address, even for somebody with authority in both.
            asStaff($admin, 'get', queueUrl($beta, "/{$alphaItem->id}"))->assertNotFound();
            asStaff($admin, 'get', queueUrl($alpha, "/{$betaItem->id}"))->assertNotFound();

            asStaff($admin, 'post', queueUrl($beta, "/{$alphaItem->id}/decisions"), ['decision' => 'approve'])
                ->assertNotFound();

            // Nor is a report's tracking code valid outside its own
            // municipality: the code carries its tenant prefix, but the
            // lookup is scoped by the database, not by the prefix.
            asStaff($admin, 'post', "/staff/tenants/{$beta->tenant_key}/issues/{$alphaIssue->public_id}/status", [
                'status' => 'acknowledged',
            ])->assertNotFound();

            $betaTrail = asStaff($admin, 'get', "/staff/tenants/{$beta->tenant_key}/audit")->assertOk();

            expect(array_column($betaTrail->json('data'), 'subject_id'))->not->toContain($alphaIssue->id);
        }, wards: 2);
    });
});

it('keeps one municipality out of another municipality trail', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        reportInQueue($tenant, $path);
        $admin = operatorAdmin();

        $trail = asStaff($admin, 'get', "/staff/tenants/{$tenant->tenant_key}/audit")->assertOk();

        // Central's own trail — staff sign-ins, declarations, role grants —
        // is not this municipality's, and must not appear in it (docs/12 §9).
        $actions = array_column($trail->json('data'), 'action');

        expect($actions)->not->toContain('staff.affiliation.declared')
            ->and($actions)->not->toContain('staff.tenant_role.granted');
    });
});
