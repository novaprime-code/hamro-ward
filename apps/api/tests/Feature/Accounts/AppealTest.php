<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\EraseAccountFromTenant;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Models\IssueAppeal;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\GrantTenantRole;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/*
| Appealing a refused report (HW-E15-F02-T03, FR-ISS-15), from the reporter's
| side and from the moderators'.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

function appealModerator(Tenant $tenant, bool $affiliated = false): StaffUser
{
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();

    app(DeclareAffiliation::class)->handle($staff, $affiliated, $affiliated ? ['party_id' => (string) Str::uuid()] : null);
    app(GrantTenantRole::class)->handle(operatorAdmin(), $staff, $tenant, TenantRole::Moderator);

    return $staff;
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function decideAppeal(StaffUser $staff, Tenant $tenant, ModerationItem $item, array $body): TestResponse
{
    return asStaff($staff, 'post', "/staff/tenants/{$tenant->tenant_key}/moderation/items/{$item->id}/decisions", $body);
}

/** @return TestResponse<Response> */
function appeal(User $user, string $code, string $message = 'The drain is on public land.'): TestResponse
{
    return testCase()->actingAs($user, 'web')
        ->postJson(rtrim((string) config('app.url'), '/')."/api/v1/me/issues/{$code}/appeal", ['message' => $message]);
}

/** @return array{0: Issue, 1: ModerationItem} */
function refusedReport(Tenant $tenant, string $path, User $reporter, StaffUser $moderator): array
{
    sendReport($reporter, $path, 1)->assertCreated();

    [$issue, $item] = inTenant($tenant, fn (): array => [Issue::query()->sole(), ModerationItem::query()->sole()]);

    decideAppeal($moderator, $tenant, $item, ['decision' => 'reject', 'reason_code' => 'not_a_civic_issue'])->assertCreated();

    return [$issue, $item];
}

it('puts a refused report back in front of the moderators, once', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $reporter = User::factory()->create();
        $moderator = appealModerator($tenant);
        [$issue, $item] = refusedReport($tenant, $path, $reporter, $moderator);

        $this->actingAs($reporter, 'web')->getJson(rtrim((string) config('app.url'), '/')."/api/v1/me/issues/{$issue->public_id}")
            ->assertOk()
            ->assertJsonPath('data.can_appeal', true)
            ->assertJsonPath('data.appeal', null);

        appeal($reporter, $issue->public_id)
            ->assertCreated()
            ->assertJsonPath('data.moderation_state', 'needs_review')
            ->assertJsonPath('data.can_appeal', false)
            ->assertJsonPath('data.appeal.message', 'The drain is on public land.');

        inTenant($tenant, function () use ($item): void {
            $reopened = ModerationItem::query()->findOrFail($item->id);

            expect($reopened->state)->toBe(ModerationState::NeedsReview)
                ->and($reopened->assigned_to)->toBeNull()
                ->and($reopened->due_at?->isFuture())->toBeTrue();

            // The trail says it happened, and not what was said.
            expect(DB::connection('tenant')->table('audit_events')->where('action', 'issue.appealed')->sole()->changes)
                ->not->toContain('public land');
        });

        // The reporter's own list follows.
        drain($tenant);
        expect(UserIssueIndexEntry::query()->sole()->moderation_state)->toBe(ModerationState::NeedsReview);

        appeal($reporter, $issue->public_id)->assertConflict()
            ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'already-appealed'));

        // Staff see the argument, and the queue says which row is an appeal.
        $base = "/staff/tenants/{$tenant->tenant_key}/moderation/items";
        asStaff($moderator, 'get', $base)->assertOk()->assertJsonPath('data.0.appealed', true);
        asStaff($moderator, 'get', "{$base}/{$item->id}")->assertOk()
            ->assertJsonPath('data.subject.appeal.message', 'The drain is on public land.');
    });
});

it('only takes an appeal against a refusal', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $reporter = User::factory()->create();
        sendReport($reporter, $path, 1)->assertCreated();
        $code = inTenant($tenant, fn (): string => Issue::query()->sole()->public_id);

        appeal($reporter, $code)->assertConflict()
            ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'nothing-to-appeal'));

        appeal($reporter, $code, '')->assertUnprocessable()->assertJsonValidationErrors('message');
        appeal($reporter, $code, str_repeat('क', 1001))->assertUnprocessable()->assertJsonValidationErrors('message');
    });
});

it("answers 404 for somebody else's report", function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$issue] = refusedReport($tenant, $path, User::factory()->create(), appealModerator($tenant));

        appeal(User::factory()->create(), $issue->public_id)->assertNotFound();

        expect(inTenant($tenant, fn (): int => IssueAppeal::query()->count()))->toBe(0);
    });
});

it('does not let whoever refused it settle the appeal alone', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $reporter = User::factory()->create();
        $refuser = appealModerator($tenant);
        $fresh = appealModerator($tenant);
        [$issue, $item] = refusedReport($tenant, $path, $reporter, $refuser);
        appeal($reporter, $issue->public_id)->assertCreated();

        asStaff($refuser, 'get', "/staff/tenants/{$tenant->tenant_key}/moderation/items/{$item->id}")
            ->assertJsonPath('data.authority.may_decide', false)
            ->assertJsonPath('data.available_decisions.0', 'request_second_approval');

        decideAppeal($refuser, $tenant, $item, ['decision' => 'reject', 'reason_code' => 'spam'])->assertConflict();

        // Somebody new may, and here they disagree with the refusal.
        decideAppeal($fresh, $tenant, $item, ['decision' => 'approve'])->assertCreated();

        $this->getJson("/api/v1/issues/{$issue->public_id}")->assertOk();
    });
});

it('does not let the two people behind a refusal answer the appeal between them', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $reporter = User::factory()->create();
        $proposer = appealModerator($tenant, affiliated: true);
        $confirmer = appealModerator($tenant);
        $fresh = appealModerator($tenant);

        sendReport($reporter, $path, 1)->assertCreated();
        [$issue, $item] = inTenant($tenant, fn (): array => [Issue::query()->sole(), ModerationItem::query()->sole()]);

        $propose = ['decision' => 'request_second_approval', 'proposes' => 'reject', 'reason_code' => 'spam'];
        decideAppeal($proposer, $tenant, $item, $propose)->assertCreated();
        decideAppeal($confirmer, $tenant, $item, ['decision' => 'confirm'])->assertCreated();

        appeal($reporter, $issue->public_id)->assertCreated();

        decideAppeal($proposer, $tenant, $item, $propose)->assertCreated();
        decideAppeal($confirmer, $tenant, $item, ['decision' => 'confirm'])->assertConflict();
        decideAppeal($fresh, $tenant, $item, ['decision' => 'confirm'])->assertCreated();

        expect(inTenant($tenant, fn (): ModerationState => Issue::query()->sole()->moderation_state))
            ->toBe(ModerationState::Rejected);

        // Looked at again and still refused: that is the end of it.
        appeal($reporter, $issue->public_id)->assertConflict();
    });
});

it('forgets the appeal when the account is erased', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $reporter = User::factory()->create();
        [$issue] = refusedReport($tenant, $path, $reporter, appealModerator($tenant));
        appeal($reporter, $issue->public_id)->assertCreated();

        inTenant($tenant, function () use ($reporter): void {
            app(EraseAccountFromTenant::class)->handle($reporter->id);

            expect(IssueAppeal::query()->count())->toBe(0)
                ->and(Issue::query()->sole()->reporter_user_id)->toBeNull();
        });
    });
});
