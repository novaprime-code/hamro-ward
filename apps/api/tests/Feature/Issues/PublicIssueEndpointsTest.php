<?php

declare(strict_types=1);

use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Enums\IssueLanguage;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\LocationPrecision;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The public issue endpoints (HW-E11-F01-T03; FR-ISS-05, FR-ISS-08,
| FR-ISS-09). Acceptance criteria:
|   - rejected and pending reports are never returned
|   - the precision rules are applied server-side
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * Stores one report directly, in whatever state the test needs. Submission
 * itself is IssueSubmissionTest's subject; what is under test here is what
 * comes back out.
 *
 * @param  array<string, mixed>  $overrides
 */
function storedReport(Tenant $tenant, array $overrides = [], int $wardNumber = 1): Issue
{
    return inTenant($tenant, function () use ($tenant, $overrides, $wardNumber): Issue {
        $approved = ($overrides['moderation_state'] ?? null) === ModerationState::Approved;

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
            'reporter_relationship' => ReporterRelationship::PermanentAddress,
            'client_fingerprint' => hash('sha256', 'public-endpoints-test'),
            'moderation_state' => ModerationState::Pending,
            'published_at' => $approved ? now() : null,
        ]);

        // The overrides land after the insert rather than spread into it, so
        // the written columns stay a literal list that analysis can check.
        if ($overrides !== []) {
            $issue->forceFill($overrides)->save();
        }

        IssueStatusEvent::query()->create([
            'issue_id' => $issue->id,
            'from_status' => null,
            'to_status' => LifecycleStatus::Open,
        ]);

        return $issue;
    });
}

/** Writes an exact point onto a stored report. */
function withPoint(Tenant $tenant, Issue $issue, float $latitude, float $longitude): void
{
    inTenant($tenant, fn () => DB::connection('tenant')->update(
        'UPDATE issues SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?',
        [$longitude, $latitude, $issue->id],
    ));
}

it('lists only approved reports, newest first', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $approved = storedReport($tenant, [
            'title' => 'Approved and visible',
            'moderation_state' => ModerationState::Approved,
        ]);

        foreach ([ModerationState::Pending, ModerationState::Rejected, ModerationState::NeedsReview, ModerationState::Flagged, ModerationState::Archived] as $state) {
            storedReport($tenant, ['title' => "Held back as {$state->value}", 'moderation_state' => $state]);
        }

        $response = testCase()->getJson("/api/v1/wards/{$path}/1/issues")->assertOk();

        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.public_id'))->toBe($approved->public_id)
            ->and($response->json('data.0.title'))->toBe('Approved and visible')
            // Every approved report is a community report, and the label is
            // the API's to state rather than the client's to infer.
            ->and($response->json('data.0.provenance'))->toBe('community_report')
            ->and($response->json('meta.total'))->toBe(1)
            ->and($response->json('meta.ward_number'))->toBe(1);

        // Not merely absent from the list: unreachable by name as well.
        $body = json_encode($response->json(), JSON_THROW_ON_ERROR);

        expect($body)->not->toContain('Held back as');
    });
});

it('answers 404 for a report that is not approved, by its own code', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $pending = storedReport($tenant);

        // 404, not 403: "this exists but you may not see it" would tell a
        // reader that somebody reported something about their street and a
        // moderator has not cleared it — the fact moderation holds back.
        testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$pending->public_id}")->assertNotFound();
    });
});

it('answers 404 for an approved report asked for under the wrong ward', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $issue = storedReport($tenant, ['moderation_state' => ModerationState::Approved]);

        testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$issue->public_id}")->assertOk();
        testCase()->getJson("/api/v1/wards/{$path}/2/issues/{$issue->public_id}")->assertNotFound();
    });
});

it('reads a tracking code as a person typed it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $issue = storedReport($tenant, ['moderation_state' => ModerationState::Approved]);

        /*
         * Lower case, and Crockford's look-alikes in the code's BODY: O for
         * 0, I and L for 1. Only the body — the four-character prefix is hex,
         * where 0 and 1 are themselves, and IssuePublicId::normalise maps
         * look-alikes in the body alone.
         *
         * Spaces are normalised too but cannot be tested through a URL: the
         * route pattern has no space in it, so such a code is a 404 from the
         * router. IssuePublicIdTest covers that half.
         */
        [$prefix, $code] = explode('-', $issue->public_id);
        $typed = strtolower($prefix).'-'.str_replace(['0', '1'], ['O', 'I'], $code);

        testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$typed}")
            ->assertOk()
            ->assertJsonPath('data.public_id', $issue->public_id);
    });
});

it('rounds an approximate point to about a hundred metres, in SQL', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $issue = storedReport($tenant, [
            'moderation_state' => ModerationState::Approved,
            'location_public_precision' => LocationPrecision::Approximate,
        ]);

        withPoint($tenant, $issue, 26.638412, 87.273945);

        $location = testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$issue->public_id}")
            ->assertOk()
            ->json('data.location');

        expect($location['precision'])->toBe('approximate')
            ->and($location['latitude'])->toBe(26.638)
            ->and($location['longitude'])->toBe(87.274)
            // A grid, not a jitter: the same point rounds the same way every
            // time, so repeated reads cannot be averaged back to the original.
            ->and(testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$issue->public_id}")->json('data.location.latitude'))
            ->toBe(26.638);
    });
});

it('returns an exact point only when the reporter chose to show one', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $issue = storedReport($tenant, [
            'moderation_state' => ModerationState::Approved,
            'location_public_precision' => LocationPrecision::Exact,
        ]);

        withPoint($tenant, $issue, 26.638412, 87.273945);

        $location = testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$issue->public_id}")
            ->json('data.location');

        expect($location['precision'])->toBe('exact')
            ->and(round((float) $location['latitude'], 6))->toBe(26.638412)
            ->and(round((float) $location['longitude'], 6))->toBe(87.273945);
    });
});

it('returns no coordinates at all for a ward-only report', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $issue = storedReport($tenant, [
            'moderation_state' => ModerationState::Approved,
            'location_public_precision' => LocationPrecision::WardOnly,
            'location_text' => 'Near the bus park',
        ]);

        withPoint($tenant, $issue, 26.638412, 87.273945);

        $location = testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$issue->public_id}")
            ->json('data.location');

        // The point is stored — a municipality may still act on it — and no
        // part of it reaches the response.
        expect($location['precision'])->toBe('ward_only')
            ->and($location['latitude'])->toBeNull()
            ->and($location['longitude'])->toBeNull()
            ->and($location['text'])->toBe('Near the bus park');
    });
});

it('shows the lifecycle timeline on a report, and not in the list', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $issue = storedReport($tenant, ['moderation_state' => ModerationState::Approved]);

        inTenant($tenant, fn () => IssueStatusEvent::query()->create([
            'issue_id' => $issue->id,
            'from_status' => LifecycleStatus::Open,
            'to_status' => LifecycleStatus::Acknowledged,
            'note_en' => 'The ward office has logged it.',
            'note_ne' => 'वडा कार्यालयले दर्ता गरेको छ।',
        ]));

        $timeline = testCase()->getJson("/api/v1/wards/{$path}/1/issues/{$issue->public_id}")
            ->assertOk()
            ->json('data.timeline');

        expect($timeline)->toHaveCount(2)
            ->and($timeline[0]['from_status'])->toBeNull()
            ->and($timeline[0]['to_status'])->toBe('open')
            ->and($timeline[1]['to_status'])->toBe('acknowledged')
            ->and($timeline[1]['note']['en'])->toBe('The ward office has logged it.')
            // Who moderated a report is staff information; what the
            // municipality said is the public fact.
            ->and($timeline[1])->not->toHaveKey('actor_staff_id');

        expect(testCase()->getJson("/api/v1/wards/{$path}/1/issues")->json('data.0'))
            ->not->toHaveKey('timeline');
    });
});

it('pages a long list', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        config(['issues.page_size' => 2]);

        foreach (range(1, 3) as $number) {
            storedReport($tenant, [
                'title' => "Report number {$number}",
                'moderation_state' => ModerationState::Approved,
            ]);
        }

        $first = testCase()->getJson("/api/v1/wards/{$path}/1/issues")->assertOk();
        $second = testCase()->getJson("/api/v1/wards/{$path}/1/issues?page=2")->assertOk();

        expect($first->json('data'))->toHaveCount(2)
            ->and($second->json('data'))->toHaveCount(1)
            ->and($second->json('meta.total'))->toBe(3)
            ->and($second->json('meta.page'))->toBe(2);
    });
});

it('is a 404 for a ward that is not published', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        testCase()->getJson("/api/v1/wards/{$path}/1/issues")->assertOk();
        testCase()->getJson("/api/v1/wards/{$path}/2/issues")->assertNotFound();
    }, wards: 1, unpublishedWards: 1);
});
