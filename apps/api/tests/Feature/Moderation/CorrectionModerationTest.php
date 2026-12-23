<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Corrections\Models\Correction;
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
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Deciding a correction (HW-E15-F02-T01; FR-COR-02, FR-MOD-01).
|
| HW-E15-F01-T01 queued corrections into a queue that SubjectState refused to
| settle: every decision on one raised "Moderation of correction is not
| implemented" and answered 500. The loud failure was deliberate and it did
| its job, but it shipped, so the first test here is the one that would have
| caught it — a moderator approving a correction end to end over HTTP.
|
| The queue path itself (membership, the admin host, recusal, two-pairs-of-
| eyes) is StaffModerationApiTest's subject and is not repeated: what is new
| about a correction is the subject, not the work.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * Staff of one municipality, declaration and all.
 *
 * Its own helper rather than StaffModerationApiTest's `moderatorOf`: Pest
 * helpers are plain global functions, so one file cannot borrow another's
 * (running this file alone would find it undefined) and cannot redeclare it
 * either (running both would fatal).
 */
function correctionStaff(Tenant $tenant, TenantRole $role = TenantRole::Moderator): StaffUser
{
    $admin = operatorAdmin();
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();

    app(DeclareAffiliation::class)->handle($staff, false);
    app(GrantTenantRole::class)->handle($admin, $staff, $tenant, $role);

    return $staff;
}

/** A report in the same queue, to prove the two are told apart. */
function reportBesideCorrection(Tenant $tenant, string $path, int $ward = 1): Issue
{
    sendReport(User::factory()->create(), $path, $ward)->assertCreated();

    return inTenant($tenant, fn (): Issue => Issue::query()->latest('submitted_at')->firstOrFail());
}

/**
 * A correction in a municipality's queue, sent the way a reader sends one,
 * with the item its submission created.
 *
 * @param  array<string, mixed>  $body
 * @return array{0: Correction, 1: ModerationItem}
 */
function correctionInQueue(Tenant $tenant, string $path, array $body = []): array
{
    sendCorrection(null, $path, $body)->assertCreated();

    return inTenant($tenant, fn (): array => [
        Correction::query()->latest('created_at')->firstOrFail(),
        ModerationItem::query()->latest('created_at')->firstOrFail(),
    ]);
}

/** The staff queue, on the admin host. */
function correctionQueueUrl(Tenant $tenant, string $suffix = ''): string
{
    return "/staff/tenants/{$tenant->tenant_key}/moderation/items{$suffix}";
}

it('lets a moderator approve a correction, which used to answer 500', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$correction, $item] = correctionInQueue($tenant, $path);

        $response = asStaff(correctionStaff($tenant), 'post', correctionQueueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'approve',
            'note' => 'Rang the office; the number on the page is indeed the old one.',
        ])->assertCreated();

        expect($response->json('data.item.state'))->toBe('approved');

        // The subject's own column is the truth, not the item's mirror of it.
        $settled = inTenant($tenant, fn (): Correction => Correction::query()->findOrFail($correction->id));

        expect($settled->state)->toBe(ModerationState::Approved)
            ->and($settled->resolution_note)->toBe('Rang the office; the number on the page is indeed the old one.');
    });
});

it('lets a moderator reject a correction', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$correction, $item] = correctionInQueue($tenant, $path);

        asStaff(correctionStaff($tenant), 'post', correctionQueueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'reject',
            'reason_code' => 'spam',
        ])->assertCreated();

        $settled = inTenant($tenant, fn (): Correction => Correction::query()->findOrFail($correction->id));

        expect($settled->state)->toBe(ModerationState::Rejected);
    });
});

it('does not let a blank note erase the words an earlier decision left', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$correction, $item] = correctionInQueue($tenant, $path);
        $moderator = correctionStaff($tenant);

        asStaff($moderator, 'post', correctionQueueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'needs_review',
            'note' => 'Cannot tell which of the two numbers on that page is meant.',
        ])->assertCreated();

        // Settled afterwards with nothing to add. Why the correction was held
        // is worth more than the blank that let it go.
        asStaff($moderator, 'post', correctionQueueUrl($tenant, "/{$item->id}/decisions"), [
            'decision' => 'approve',
        ])->assertCreated();

        $settled = inTenant($tenant, fn (): Correction => Correction::query()->findOrFail($correction->id));

        expect($settled->state)->toBe(ModerationState::Approved)
            ->and($settled->resolution_note)->toBe('Cannot tell which of the two numbers on that page is meant.');
    });
});

it('gives a correction row a headline a moderator can tell from the next one', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        correctionInQueue($tenant, $path, [
            'page_url' => '/ne/about',
            'message' => 'The phone number for the ward office is out of date; it rings a fax machine.',
        ]);

        $rows = asStaff(correctionStaff($tenant), 'get', correctionQueueUrl($tenant))->assertOk()->json('data');

        expect($rows)->toHaveCount(1)
            // Not the literal word "correction", which is what every row said
            // before the queue learned to read one.
            ->and($rows[0]['title'])->toBe('The phone number for the ward office is out of date; it rings a fax machine.')
            ->and($rows[0]['category'])->toBe('/ne/about')
            ->and($rows[0]['subject_type'])->toBe('correction');
    });
});

it('cuts a long correction on a word, counting characters and not bytes', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        // Devanagari: 120 characters, far more than 80 bytes. A cut made in
        // bytes would land mid-character and render as a broken box.
        $message = str_repeat('नम्बर गलत छ ', 10);

        correctionInQueue($tenant, $path, ['message' => $message]);

        $title = asStaff(correctionStaff($tenant), 'get', correctionQueueUrl($tenant))
            ->assertOk()
            ->json('data.0.title');

        expect($title)->toEndWith('…')
            ->and(mb_strlen((string) $title))->toBeLessThanOrEqual(81)
            ->and(mb_check_encoding((string) $title, 'UTF-8'))->toBeTrue();
    });
});

it('shows a moderator the correction, the page it is about and nothing about who sent it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $item] = correctionInQueue($tenant, $path, [
            'page_url' => '/ne/about',
            'message' => 'The ward office phone number is wrong.',
            'suggested_source_url' => 'https://example.gov.np/notice/14',
            'reporter_contact' => 'sita@example.com',
        ]);

        $response = asStaff(correctionStaff($tenant), 'get', correctionQueueUrl($tenant, "/{$item->id}"))->assertOk();

        expect($response->json('data.subject.type'))->toBe('correction')
            ->and($response->json('data.subject.message'))->toBe('The ward office phone number is wrong.')
            ->and($response->json('data.subject.page_url'))->toBe('/ne/about')
            ->and($response->json('data.subject.suggested_source_url'))->toBe('https://example.gov.np/notice/14')
            // Told that somebody could be asked, never how to ask them.
            ->and($response->json('data.subject.has_contact'))->toBeTrue()
            ->and($response->json('data.available_decisions'))->toContain('approve', 'reject');

        /*
         * The contact is held encrypted so that a reply path can use it one
         * day (HW-E15-F02-T02). Reading the queue is open to every role in a
         * municipality, so putting it in this body would hand the address to
         * the widest audience in the system to answer a question nothing is
         * built to ask yet.
         */
        expect($response->getContent())->not->toContain('sita@example.com');
    });
});

it('serves the corrections queue on its own, apart from the reports', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        reportBesideCorrection($tenant, $path);
        correctionInQueue($tenant, $path);

        $staff = correctionStaff($tenant, TenantRole::Verifier);

        $corrections = asStaff($staff, 'get', correctionQueueUrl($tenant).'?queue=corrections')->assertOk();
        $issues = asStaff($staff, 'get', correctionQueueUrl($tenant).'?queue=issues')->assertOk();

        expect($corrections->json('data'))->toHaveCount(1)
            ->and($corrections->json('data.0.subject_type'))->toBe('correction')
            ->and($issues->json('data'))->toHaveCount(1)
            ->and($issues->json('data.0.subject_type'))->toBe('issue')
            // Both at once, which is the default, so a small team working one
            // list is not made to choose.
            ->and(asStaff($staff, 'get', correctionQueueUrl($tenant))->json('data'))->toHaveCount(2);
    });
});

it('gives a correction the longer turnaround its queue is configured for', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        reportBesideCorrection($tenant, $path);
        correctionInQueue($tenant, $path);

        $rows = asStaff(correctionStaff($tenant), 'get', correctionQueueUrl($tenant))->assertOk()->json('data');

        /** @var array<string, array<string, mixed>> $byType */
        $byType = [];

        foreach ((array) $rows as $row) {
            $byType[(string) $row['subject_type']] = $row;
        }

        // 72 hours against a report's 24 (config/moderation.php): a wrong
        // phone number is not the emergency an unreviewed report is.
        expect($byType['correction']['due_at'])->not->toBeNull()
            ->and($byType['issue']['due_at'])->not->toBeNull()
            ->and($byType['correction']['due_at'])->toBeGreaterThan($byType['issue']['due_at']);
    });
});
