<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\TenantIssueCategory;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\ChangeSetting;
use App\Modules\Tenancy\Models\PlatformSetting;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\Settings\SettingKey;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The submission kill switch (HW-E11-F01-T04; FR-ISS-10, docs/12 §12.4).
| Acceptance criteria:
|   - the toggle is audited, and submissions stop within a minute
|   - pausing municipality A does not affect municipality B
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);

    withAdminHost();
});

/**
 * The body the endpoint requires: the value, a reason, and the confirmation
 * the dialog in §12.4 asks for.
 *
 * @return array<string, mixed>
 */
function pauseBody(bool $paused, string $reason = 'Moderation capacity is short this week.'): array
{
    return ['value' => $paused, 'reason' => $reason, 'confirm' => true];
}

// -- the platform switch -----------------------------------------------------

it('pauses submissions everywhere, and lets them through again', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $staff = operatorAdmin();
        $user = User::factory()->create();

        sendReport($user, $path, 1)->assertCreated();

        asStaff($staff, 'PUT', '/staff/settings/issues.submissions_paused', pauseBody(true))
            ->assertOk()
            ->assertJsonPath('data.value', true)
            ->assertJsonPath('data.scope', 'platform');

        /*
         * No cache to wait out: the setting is read from the database on
         * every submission, so "within one minute" is really "on the next
         * request". A cached switch would be a second place for it to be
         * wrong, for the sake of one primary-key lookup per report.
         */
        $refused = sendReport($user, $path, 1);
        $refused->assertStatus(503);

        expect($refused->headers->get('Content-Type'))->toContain('application/problem+json')
            ->and($refused->json('type'))->toBe('/problems/submissions-paused')
            ->and($refused->headers->get('Retry-After'))->not->toBeNull()
            // The wording the form shows (docs/09 §5.5): existing reports
            // stay visible, and nobody is being accused of anything.
            ->and($refused->json('detail'))->toContain('Existing reports are still visible');

        expect(inTenant($tenant, fn () => Issue::query()->count()))->toBe(1);

        asStaff($staff, 'PUT', '/staff/settings/issues.submissions_paused', pauseBody(false))
            ->assertOk();

        sendReport($user, $path, 1)->assertCreated();
    });
});

it('audits the toggle in central, with the reason the operator gave', function (): void {
    $staff = operatorAdmin();

    asStaff($staff, 'PUT', '/staff/settings/issues.submissions_paused', pauseBody(true, 'Coordinated spam from one district.'))
        ->assertOk();

    $event = AuditEvent::query()->where('action', ChangeSetting::PLATFORM_CHANGED)->sole();

    expect($event->actor_id)->toBe($staff->id)
        ->and($event->changes['key'])->toBe(SettingKey::IssuesSubmissionsPaused->value)
        ->and($event->changes['before'])->toBeNull()
        ->and($event->changes['after'])->toBeTrue()
        ->and($event->changes['reason'])->toBe('Coordinated spam from one district.');

    // The row carries the reason too, so the current state explains itself
    // without anyone reading the trail.
    expect(PlatformSetting::query()->whereKey(SettingKey::IssuesSubmissionsPaused->value)->sole()->reason)
        ->toBe('Coordinated spam from one district.');
});

// -- the per-municipality switch ---------------------------------------------

it('pauses one municipality without touching the next', function (): void {
    withLiveMunicipality(function (Tenant $alpha, string $alphaPath): void {
        withLiveMunicipality(function (Tenant $beta, string $betaPath) use ($alpha, $alphaPath): void {
            $staff = operatorAdmin();
            $user = User::factory()->create();

            asStaff($staff, 'PUT', "/staff/tenants/{$alpha->tenant_key}/settings/issues.submissions_paused", pauseBody(true))
                ->assertOk()
                ->assertJsonPath('data.scope', 'tenant')
                ->assertJsonPath('data.tenant_key', $alpha->tenant_key);

            sendReport($user, $alphaPath, 1)->assertStatus(503);
            sendReport($user, $betaPath, 1)->assertCreated();

            // The override is a row in the paused municipality's own
            // database, and in no other.
            expect(inTenant($alpha, fn () => TenantSetting::query()->count()))->toBe(1)
                ->and(inTenant($beta, fn () => TenantSetting::query()->count()))->toBe(0);
        });
    });
});

it('audits a municipality\'s pause in that municipality, so its export carries it', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $staff = operatorAdmin();

        asStaff($staff, 'PUT', "/staff/tenants/{$tenant->tenant_key}/settings/issues.submissions_paused", pauseBody(true))
            ->assertOk();

        $event = inTenant($tenant, fn () => TenantAuditEvent::query()
            ->where('action', ChangeSetting::TENANT_CHANGED)
            ->sole());

        expect($event->actor_id)->toBe($staff->id)
            ->and($event->changes['after'])->toBeTrue();

        // Not in central: a municipality's own setting is its own history.
        expect(AuditEvent::query()->where('action', ChangeSetting::TENANT_CHANGED)->exists())->toBeFalse();
    });
});

it('cannot be let through by a municipality that says it is not paused', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $staff = operatorAdmin();
        $user = User::factory()->create();

        // A municipality that was paused and resumed holds a stored `false`.
        asStaff($staff, 'PUT', "/staff/tenants/{$tenant->tenant_key}/settings/issues.submissions_paused", pauseBody(true))->assertOk();
        asStaff($staff, 'PUT', "/staff/tenants/{$tenant->tenant_key}/settings/issues.submissions_paused", pauseBody(false))->assertOk();

        sendReport($user, $path, 1)->assertCreated();

        /*
         * Now the platform pauses. Under §12.4's general rule the tenant
         * value would win and this municipality would keep accepting reports
         * — which is not what a kill switch is for. Settings::paused is OR
         * for exactly this case.
         */
        asStaff($staff, 'PUT', '/staff/settings/issues.submissions_paused', pauseBody(true))->assertOk();

        sendReport($user, $path, 1)->assertStatus(503);
    });
});

// -- who may throw it --------------------------------------------------------

it('refuses staff who are not operator admins', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $staff = StaffUser::factory()->twoFactorConfirmed()->create();

        asStaff($staff, 'PUT', '/staff/settings/issues.submissions_paused', pauseBody(true))
            ->assertForbidden();

        asStaff($staff, 'PUT', "/staff/tenants/{$tenant->tenant_key}/settings/issues.submissions_paused", pauseBody(true))
            ->assertForbidden();

        expect(PlatformSetting::query()->count())->toBe(0);
    });
});

it('is not served on the public host at all', function (): void {
    $staff = operatorAdmin();

    testCase()->actingAs($staff, 'staff')
        ->withHeaders(['Origin' => 'http://hamroward.test'])
        ->putJson('http://hamroward.test/api/v1/staff/settings/issues.submissions_paused', pauseBody(true))
        ->assertNotFound();

    expect(PlatformSetting::query()->count())->toBe(0);
});

// -- what may be set ---------------------------------------------------------

it('requires a reason and a confirmation, and refuses an unknown key', function (): void {
    $staff = operatorAdmin();
    $key = '/staff/settings/issues.submissions_paused';

    asStaff($staff, 'PUT', $key, ['value' => true, 'confirm' => true])
        ->assertJsonValidationErrors('reason');

    asStaff($staff, 'PUT', $key, ['value' => true, 'reason' => 'spam', 'confirm' => true])
        ->assertJsonValidationErrors('reason');

    asStaff($staff, 'PUT', $key, ['value' => true, 'reason' => 'Moderation capacity is short.'])
        ->assertJsonValidationErrors('confirm');

    asStaff($staff, 'PUT', $key, ['value' => 'perhaps', 'reason' => 'Moderation capacity is short.', 'confirm' => true])
        ->assertJsonValidationErrors('value');

    // A typo must not create a setting that reads plausibly and controls
    // nothing: SettingKey is an allowlist.
    asStaff($staff, 'PUT', '/staff/settings/issues.submisions_paused', pauseBody(true))
        ->assertNotFound();

    expect(PlatformSetting::query()->count())->toBe(0);
});

// -- what the form is told before it draws anything ---------------------------

/*
| The report form asks one question before it draws (HW-E11-F02-T01, 09 §5.5):
| may anyone report here, about what, and within what bounds. §5.5 says a
| paused municipality shows NO form, which a client can only honour if it is
| told before a citizen has written anything.
*/

it('tells the report form which categories this municipality accepts', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $response = testCase()->getJson("/api/v1/wards/{$path}/1/issues/new")->assertOk();

        expect($response->json('data.submissions_paused'))->toBeFalse()
            ->and($response->json('data.categories'))->toHaveCount(14)
            // In the order the catalogue sets, not the order rows happen to
            // come back in: "Other" is last on the screen because it is last
            // in the list (05 §6.1).
            ->and($response->json('data.categories.0.key'))->toBe('roads')
            ->and($response->json('data.categories.13.key'))->toBe('other')
            ->and($response->json('data.categories.0.label.ne'))->not->toBeNull()
            ->and($response->json('data.categories.0.icon'))->toBe('construction')
            // The bounds the live counters show, which are the request rules
            // and the database's CHECK constraints.
            ->and($response->json('data.limits.title_max'))->toBe(120)
            ->and($response->json('data.limits.description_min'))->toBe(10)
            // And where the report would go, named.
            ->and($response->json('data.ward.number'))->toBe(1)
            ->and($response->json('data.local_level.name.en'))->not->toBeNull()
            ->and($response->json('data.review_hours'))->toBe(24)
            // Never cached: a cached "open" would keep a form on screen after
            // the operator pulled it.
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    });
});

it('leaves a deactivated category out, so the form cannot offer one that would be refused', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        inTenant($tenant, function (): void {
            TenantIssueCategory::query()->where('key', 'drainage')->update(['is_active' => false]);
        });

        $keys = array_column(
            testCase()->getJson("/api/v1/wards/{$path}/1/issues/new")->assertOk()->json('data.categories'),
            'key',
        );

        expect($keys)->toHaveCount(13)->and($keys)->not->toContain('drainage');

        // And the submission endpoint agrees — which is the whole point of
        // reading the list from the municipality's own replica.
        sendReport(User::factory()->create(), $path, 1, ['category_key' => 'drainage'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('category_key');
    });
});

it('says reporting is paused, and offers nothing to choose from', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        asStaff(operatorAdmin(), 'PUT', '/staff/settings/issues.submissions_paused', pauseBody(true))->assertOk();

        $response = testCase()->getJson("/api/v1/wards/{$path}/1/issues/new")->assertOk();

        expect($response->json('data.submissions_paused'))->toBeTrue()
            // Empty rather than absent: the shape does not change, and there
            // is nothing to choose from while reporting is off.
            ->and($response->json('data.categories'))->toBe([]);
    });
});

it('answers 404 for a ward the municipality has not published', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        // The same answer the ward page gives, so a citizen cannot be invited
        // to report about a ward that is not there.
        testCase()->getJson("/api/v1/wards/{$path}/9/issues/new")->assertNotFound();
    }, wards: 2, unpublishedWards: 1);
});
