<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Issues\Enums\ReportingScope;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\ChangeSetting;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\Settings\SettingKey;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The settings a staff screen reads and writes (HW-E30-F02-T03, T04;
| docs/12 §12.4, 09 §6).
|
| The kill switch's own behaviour is SubmissionKillSwitchTest's; this is about
| the endpoints the settings screen needs: what it may read, who may change a
| value, and what a bad value does.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);

    withAdminHost();
});

/**
 * The rows of a settings response, keyed by setting key, so a test can name
 * the one it is about.
 *
 * @return array<string, array<string, mixed>>
 */
function settingsByKey(mixed $rows): array
{
    $byKey = [];

    foreach (is_array($rows) ? $rows : [] as $row) {
        if (is_array($row) && is_string($row['key'] ?? null)) {
            $byKey[$row['key']] = $row;
        }
    }

    return $byKey;
}

/** @return array<string, mixed> */
function settingBody(mixed $value, string $reason = 'Brigading from outside the ward this week.'): array
{
    return ['value' => $value, 'reason' => $reason, 'confirm' => true];
}

// -- reading -----------------------------------------------------------------

it('lists every setting and its platform value for an operator admin', function (): void {
    $response = asStaff(operatorAdmin(), 'GET', '/staff/settings')->assertOk();

    $byKey = settingsByKey($response->json('data'));

    /*
     * Every case of the allowlist, so the screen can draw the controls
     * without holding its own copy of it — a second list is a list that goes
     * out of date silently (SettingKey's whole reason for existing).
     */
    expect(array_keys($byKey))->toEqualCanonicalizing(array_column(SettingKey::cases(), 'value'));

    expect($byKey['issues.reporting_scope']['value'])->toBe('any_ward')
        ->and($byKey['issues.saved_ward_cooldown_hours']['value'])->toBe(72)
        ->and($byKey['issues.submissions_paused']['value'])->toBeFalse();
});

it('keeps the platform settings away from staff who are not operator admins', function (): void {
    asStaff(plainStaff(), 'GET', '/staff/settings')->assertStatus(403);
});

it('shows a municipality the default, its own override and what is in force', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        app(ChangeSetting::class)->tenant(
            $tenant,
            SettingKey::IssuesReportingScope,
            ReportingScope::SavedWardsOnly->value,
            'A harassment campaign is running here.',
            operatorAdmin()->id,
        );

        $rows = settingsByKey(
            asStaff(operatorAdmin(), 'GET', "/staff/tenants/{$tenant->tenant_key}/settings")
                ->assertOk()
                ->json('data'),
        );

        /*
         * All three, because "saved wards only" on its own does not tell an
         * operator whether this municipality chose it or inherited it — and
         * the confirmation dialog has to be able to say which it is about to
         * change.
         */
        $scope = $rows['issues.reporting_scope'];

        expect($scope['platform'])->toBe('any_ward')
            ->and($scope['override'])->toBe('saved_wards_only')
            ->and($scope['effective'])->toBe('saved_wards_only');

        // Untouched here, so no override and the default in force.
        $cooldown = $rows['issues.saved_ward_cooldown_hours'];

        expect($cooldown['platform'])->toBe(72)
            ->and($cooldown['override'])->toBeNull()
            ->and($cooldown['effective'])->toBe(72);
    });
});

it('lets a moderator read their own municipality settings but not change them', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $staff = plainStaff();
        $staff->memberships()->create(['tenant_id' => $tenant->id, 'role' => TenantRole::Moderator->value]);

        /*
         * Reading is context a moderator needs — "reporting is paused here"
         * explains an empty queue — while changing it stays the operator
         * admin's (§12.4).
         */
        asStaff($staff, 'GET', "/staff/tenants/{$tenant->tenant_key}/settings")->assertOk();

        asStaff($staff, 'PUT', "/staff/tenants/{$tenant->tenant_key}/settings/issues.reporting_scope",
            settingBody('saved_wards_only'))->assertStatus(403);
    });
});

it('does not admit that a municipality exists to staff with no membership there', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        // 404, not 403: a stranger must not learn the place is on the platform.
        asStaff(plainStaff(), 'GET', "/staff/tenants/{$tenant->tenant_key}/settings")->assertStatus(404);
    });
});

// -- writing -----------------------------------------------------------------

it('changes the reporting scope for one municipality and writes it down', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        $staff = operatorAdmin();

        asStaff($staff, 'PUT', "/staff/tenants/{$tenant->tenant_key}/settings/issues.reporting_scope",
            settingBody('saved_wards_only'))
            ->assertOk()
            ->assertJsonPath('data.value', 'saved_wards_only')
            ->assertJsonPath('data.scope', 'tenant');

        $stored = inTenant($tenant, fn () => TenantSetting::query()
            ->whereKey(SettingKey::IssuesReportingScope->value)
            ->sole());

        // A string in jsonb, not an enum object and not a serialised one.
        expect($stored->value)->toBe('saved_wards_only')
            ->and($stored->reason)->toBe('Brigading from outside the ward this week.');

        $event = inTenant($tenant, fn () => TenantAuditEvent::query()
            ->where('action', ChangeSetting::TENANT_CHANGED)
            ->sole());

        expect($event->changes['key'])->toBe('issues.reporting_scope')
            // Nothing was set before, so the trail says so rather than
            // inventing the default as a previous decision.
            ->and($event->changes['before'])->toBeNull()
            ->and($event->changes['after'])->toBe('saved_wards_only')
            ->and($event->changes['reason'])->toBe('Brigading from outside the ward this week.');
    });
});

it('records the platform cooldown as a number, in the central trail', function (): void {
    $staff = operatorAdmin();

    asStaff($staff, 'PUT', '/staff/settings/issues.saved_ward_cooldown_hours', settingBody(24))
        ->assertOk()
        ->assertJsonPath('data.value', 24);

    $event = AuditEvent::query()->where('action', ChangeSetting::PLATFORM_CHANGED)->sole();

    expect($event->changes['after'])->toBe(24);
});

it('refuses a scope that is not one of the two', function (): void {
    asStaff(operatorAdmin(), 'PUT', '/staff/settings/issues.reporting_scope', settingBody('my_ward_only'))
        ->assertStatus(422)
        ->assertJsonValidationErrors('value');
});

it('refuses a cooldown longer than a month', function (): void {
    /*
     * 720 hours is the ceiling: past thirty days a cooldown stops being a
     * cooldown and becomes a ban on reporting in a ward somebody has just
     * moved to.
     */
    asStaff(operatorAdmin(), 'PUT', '/staff/settings/issues.saved_ward_cooldown_hours', settingBody(721))
        ->assertStatus(422)
        ->assertJsonValidationErrors('value');

    asStaff(operatorAdmin(), 'PUT', '/staff/settings/issues.saved_ward_cooldown_hours', settingBody(720))
        ->assertOk();
});

it('insists on a reason and on the confirmation the dialog shows', function (): void {
    $staff = operatorAdmin();

    asStaff($staff, 'PUT', '/staff/settings/issues.reporting_scope',
        ['value' => 'saved_wards_only', 'confirm' => true])
        ->assertStatus(422)
        ->assertJsonValidationErrors('reason');

    asStaff($staff, 'PUT', '/staff/settings/issues.reporting_scope',
        ['value' => 'saved_wards_only', 'reason' => 'Brigading from outside the ward.'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('confirm');
});

it('answers 404 for a setting nobody has defined', function (): void {
    // The allowlist, enforced: a typo must not create a plausible-looking
    // setting that controls nothing.
    asStaff(operatorAdmin(), 'PUT', '/staff/settings/issues.reporting_scoop', settingBody('any_ward'))
        ->assertStatus(404);

    asStaff(operatorAdmin(), 'GET', '/staff/settings')
        ->assertOk()
        ->assertJsonMissing(['key' => 'issues.reporting_scoop']);
});

it('keeps a citizen out of the settings endpoints entirely', function (): void {
    // On the admin host the guard is staff's; a citizen session is nobody here.
    expect(StaffUser::query()->count())->toBe(0);

    testCase()->getJson(rtrim((string) config('app.url'), '/').'/api/v1/staff/settings')
        ->assertStatus(404);
});
