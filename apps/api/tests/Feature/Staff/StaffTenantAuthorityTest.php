<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\GrantTenantRole;
use App\Modules\Staff\Actions\RevokeTenantRole;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\StaffMembership;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Staff\Support\StaffAffiliation;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
| Staff identity and per-municipality authority (HW-E13-F01-T01, docs/12 §11.5).
| Acceptance criteria:
|   - membership roles moderator/verifier/data_editor/viewer per tenant
|   - moderator of tenant A gets 403/404 on tenant B
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // The staff endpoints below answer only on the admin host.
    withAdminHost();

    // A stand-in for the staff endpoints that arrive with moderation
    // (HW-E14-F01-T03): signed in on the staff guard, authorised per tenant.
    Route::middleware(['web', 'auth:staff'])->get('/_test/staff/{tenantKey}/queue', function (string $tenantKey) {
        Gate::forUser(auth('staff')->user())->authorize('moderate', Tenant::query()->where('tenant_key', $tenantKey)->firstOrFail());

        return response()->noContent();
    });
});

/**
 * An operator admin and two municipalities, nobody a member of either.
 *
 * @return array{0: StaffUser, 1: Tenant, 2: Tenant} admin, Koshara, Sonapur
 */
function staffWorld(): array
{
    return [StaffUser::factory()->operatorAdmin()->create(), Tenant::factory()->create(), Tenant::factory()->create()];
}

/**
 * A restricted role now needs an affiliation declaration on file before it can
 * be granted (D-002 rule 1, HW-E13-F01-T04). These tests are about where a
 * role reaches, not about that gate, so the declaration is part of the
 * fixture — the gate has a test of its own below.
 */
function grant(StaffUser $admin, StaffUser $staff, Tenant $tenant, TenantRole $role): StaffMembership
{
    if ($role->isRestricted() && ! app(StaffAffiliation::class)->hasDeclared($staff)) {
        app(DeclareAffiliation::class)->handle($staff, false);
    }

    return app(GrantTenantRole::class)->handle($admin, $staff, $tenant, $role);
}

it('will not make somebody a moderator before they have declared an affiliation', function (): void {
    [$admin, $koshara] = staffWorld();
    $staff = StaffUser::factory()->create();

    expect(fn () => app(GrantTenantRole::class)->handle($admin, $staff, $koshara, TenantRole::Moderator))
        ->toThrow(StaffAuthorityException::class)
        ->and(fn () => app(GrantTenantRole::class)->handle($admin, $staff, $koshara, TenantRole::Verifier))
        ->toThrow(StaffAuthorityException::class);

    /*
     * The roles D-002 keeps open to everyone need no declaration: outreach,
     * documents, translation and field checks are not restricted work.
     */
    expect(grant($admin, $staff, $koshara, TenantRole::Viewer)->role)->toBe(TenantRole::Viewer);

    /*
     * And DECLARING AN AFFILIATION is not a bar — this is the part that is
     * easy to get backwards. An affiliated volunteer may moderate; what their
     * approvals then need is confirmation across affiliations
     * (HW-E14-F01-T01). What is barred is nobody knowing either way.
     */
    app(DeclareAffiliation::class)->handle($staff, true, ['organization' => 'A students union']);

    expect(app(GrantTenantRole::class)->handle($admin, $staff, $koshara, TenantRole::Moderator)->role)
        ->toBe(TenantRole::Moderator);
});

it('confines a moderator to the municipality they moderate', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $moderator = StaffUser::factory()->create();
    grant($admin, $moderator, $koshara, TenantRole::Moderator);

    $this->actingAs($moderator, 'staff')->get("/_test/staff/{$koshara->tenant_key}/queue")->assertNoContent();

    // No membership in Sonapur: the queue does not exist, as far as they know.
    $this->actingAs($moderator, 'staff')->get("/_test/staff/{$sonapur->tenant_key}/queue")->assertNotFound();
});

it('answers 403 to a member of the municipality in another role', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $viewer = StaffUser::factory()->create();
    grant($admin, $viewer, $sonapur, TenantRole::Viewer);

    $this->actingAs($viewer, 'staff')->get("/_test/staff/{$sonapur->tenant_key}/queue")->assertForbidden();
});

it('lets each role do its own job and only that', function (TenantRole $role, string $allowed): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $staff = StaffUser::factory()->create();
    grant($admin, $staff, $koshara, $role);

    foreach (['view', 'moderate', 'verify', 'editData', 'manage'] as $ability) {
        $expected = $ability === 'view' || $ability === $allowed;

        expect(Gate::forUser($staff)->allows($ability, $koshara))->toBe($expected, "{$role->value} → {$ability}");
    }
})->with([
    'moderator' => [TenantRole::Moderator, 'moderate'],
    'verifier' => [TenantRole::Verifier, 'verify'],
    'data editor' => [TenantRole::DataEditor, 'editData'],
    'viewer' => [TenantRole::Viewer, 'view'],
]);

it('gives the operator admin every municipality, and an inactive account nothing', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    expect(Gate::forUser($admin)->allows('moderate', $sonapur))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('manage', $koshara))->toBeTrue();

    $former = StaffUser::factory()->create();
    grant($admin, $former, $koshara, TenantRole::Moderator);
    $former->forceFill(['is_active' => false])->save();

    expect(Gate::forUser($former->refresh())->inspect('view', $koshara)->status())->toBe(404);
});

it('changes a role by revoking and granting, keeping the history, and audits both', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $staff = StaffUser::factory()->create();
    $first = grant($admin, $staff, $koshara, TenantRole::Viewer);

    expect(grant($admin, $staff, $koshara, TenantRole::Viewer)->id)->toBe($first->id);

    grant($admin, $staff, $koshara, TenantRole::Moderator);

    $rows = StaffMembership::query()->where('staff_user_id', $staff->id)->orderBy('granted_at')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->revoked_at)->not->toBeNull()
        ->and($rows[0]->revoked_by)->toBe($admin->id)
        ->and($rows[1]->role)->toBe(TenantRole::Moderator)
        ->and($staff->roleIn($koshara))->toBe(TenantRole::Moderator)
        // Ordered by the identity column, which is insertion order: all three
        // events land in the same second, so without this the database may
        // hand them back in any order and the run fails at random.
        ->and(AuditEvent::query()->where('actor_id', $admin->id)->orderBy('id')->pluck('action')->all())
        ->toBe(['staff_membership.granted', 'staff_membership.revoked', 'staff_membership.granted']);

    app(RevokeTenantRole::class)->handle($admin, $rows[1]);

    expect(Gate::forUser($staff)->inspect('view', $koshara)->status())->toBe(404);
});

it('lets only an operator admin hand out authority', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $moderator = StaffUser::factory()->create();
    grant($admin, $moderator, $koshara, TenantRole::Moderator);

    expect(fn () => app(GrantTenantRole::class)->handle($moderator, StaffUser::factory()->create(), $koshara, TenantRole::Moderator))
        ->toThrow(StaffAuthorityException::class)
        ->and(fn () => app(GrantTenantRole::class)->handle($admin, StaffUser::factory()->inactive()->create(), $koshara, TenantRole::Viewer))
        ->toThrow(StaffAuthorityException::class);
});

it('keeps memberships in the database as a record: one live row, never edited or deleted', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $staff = StaffUser::factory()->create();
    $membership = grant($admin, $staff, $koshara, TenantRole::Viewer);

    expectRejectedByDatabase(fn () => StaffMembership::query()->create([
        'staff_user_id' => $staff->id, 'tenant_id' => $koshara->id, 'role' => 'moderator',
    ]));
    expectRejectedByDatabase(fn () => $membership->forceFill(['role' => 'moderator'])->save());
    expectRejectedByDatabase(fn () => $membership->delete());
    // Past the model's enum cast, to prove the database's own check.
    expectRejectedByDatabase(fn () => DB::connection('central')->table('staff_memberships')->insert([
        'id' => (string) Str::uuid(), 'staff_user_id' => $staff->id, 'tenant_id' => $sonapur->id, 'role' => 'owner',
    ]));
    expectRejectedByDatabase(fn () => StaffUser::factory()->create(['email' => strtoupper($staff->email)]));
});

it('keeps staff secrets out of serialised output', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $staff = StaffUser::factory()->create();
    $staff->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP'])->save();

    expect($staff->refresh()->toArray())->not->toHaveKeys(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token']);
});

/*
| The municipality switcher's contents (HW-E14-F02-T01, 09 §6). `memberships`
| answers "what was granted to me"; `tenants` answers "where may these screens
| point", and the two differ for an operator admin, who holds no membership and
| may nonetheless work every municipality.
*/

it('tells a member of staff which municipalities their screens may address, by name', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    $staff = plainStaff();
    grant($admin, $staff, $koshara, TenantRole::Moderator);

    $body = asStaff($staff, 'GET', '/staff/me')->assertOk()->json('data');

    expect($body['tenants'])->toHaveCount(1)
        ->and($body['tenants'][0]['tenant_key'])->toBe($koshara->tenant_key)
        ->and($body['tenants'][0]['role'])->toBe('moderator')
        ->and($body['tenants'][0]['name']['en'])->toBe($koshara->adminUnit->name_en)
        ->and($body['tenants'][0]['name']['ne'])->toBe($koshara->adminUnit->name_ne)
        // The one they are not a member of is not in the list, named or otherwise.
        ->and(json_encode($body))->not->toContain($sonapur->tenant_key);
});

it('gives an operator admin every workable municipality and no invented role', function (): void {
    [$admin, $koshara, $sonapur] = staffWorld();

    // Archived and suspended municipalities are not workable, so they are not
    // offered: ResolveStaffTenant would answer 503 for either.
    $archived = Tenant::factory()->create(['status' => 'archived']);
    $suspended = Tenant::factory()->create(['status' => 'suspended']);

    // Every staff endpoint needs confirmed two-factor, which staffWorld()'s
    // admin does not have — and the database will not let one be faked
    // without a secret, so this is a properly enrolled operator admin.
    $enrolled = StaffUser::factory()->operatorAdmin()->twoFactorConfirmed()->create();

    $body = asStaff($enrolled, 'GET', '/staff/me')->assertOk()->json('data');
    $keys = array_column($body['tenants'], 'tenant_key');

    expect($body['memberships'])->toBe([])
        ->and($keys)->toContain($koshara->tenant_key)
        ->and($keys)->toContain($sonapur->tenant_key)
        ->and($keys)->not->toContain($archived->tenant_key)
        ->and($keys)->not->toContain($suspended->tenant_key)
        // Acting by global role is not the same as holding a tenant role, and
        // the payload says so rather than claiming one.
        ->and(array_column($body['tenants'], 'role'))->toBe([null, null]);
});
