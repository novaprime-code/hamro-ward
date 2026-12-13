<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\ReviewAffiliationDeclaration;
use App\Modules\Staff\Models\AffiliationDeclaration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Affiliation declarations (HW-E13-F01-T04; D-002, docs/01 §8.2 rule 1).
| Acceptance criteria:
|   - every volunteer declares, and only for themselves
|   - the declaration is private: readable by its owner and by operator_admin,
|     by nobody else, and encrypted at rest
|   - an operator admin records having reviewed it
|   - the audit trail says a declaration happened, never what it said
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
});

/**
 * @param  array<string, mixed>  $details
 * @return array<string, mixed>
 */
function affiliationBody(bool $has = true, array $details = []): array
{
    return [
        'has_affiliation' => $has,
        'details' => $has ? ($details === [] ? ['organization' => 'Student union', 'role' => 'Member'] : $details) : null,
    ];
}

// -- declaring ---------------------------------------------------------------

it('lets a member of staff declare no affiliation', function (): void {
    $staff = plainStaff();

    asStaff($staff, 'PUT', '/staff/me/affiliation', affiliationBody(false))
        ->assertOk()
        ->assertJsonPath('data.has_affiliation', false)
        ->assertJsonPath('data.details', null)
        ->assertJsonPath('data.reviewed_at', null);

    expect(AffiliationDeclaration::query()->where('staff_user_id', $staff->id)->exists())->toBeTrue();
});

it('lets a member of staff declare an affiliation, and reads it back', function (): void {
    $staff = plainStaff();
    $party = (string) Str::uuid();

    asStaff($staff, 'PUT', '/staff/me/affiliation', affiliationBody(true, [
        'party_id' => $party,
        'organization' => 'Free Students Union',
        'role' => 'Ward committee member',
        'since' => '2024-05-01',
    ]))->assertOk()->assertJsonPath('data.has_affiliation', true);

    asStaff($staff, 'GET', '/staff/me/affiliation')
        ->assertOk()
        ->assertJsonPath('data.details.party_id', $party)
        ->assertJsonPath('data.details.organization', 'Free Students Union');
});

it('answers with nothing at all when somebody has not declared yet', function (): void {
    asStaff(plainStaff(), 'GET', '/staff/me/affiliation')
        ->assertOk()
        ->assertJsonPath('data', null);
});

it('refuses a declared affiliation that names nothing', function (): void {
    asStaff(plainStaff(), 'PUT', '/staff/me/affiliation', ['has_affiliation' => true, 'details' => null])
        ->assertStatus(422)
        ->assertJsonPath('type', '/problems/affiliation-details-required');
});

it('keeps only the latest declaration, and sends it back for review', function (): void {
    $staff = plainStaff();
    $admin = operatorAdmin();

    asStaff($staff, 'PUT', '/staff/me/affiliation', affiliationBody(false))->assertOk();
    asStaff($admin, 'POST', "/staff/affiliations/{$staff->id}/review")->assertOk();

    asStaff($staff, 'GET', '/staff/me/affiliation')->assertJsonPath('data.reviewed_at', fn ($at) => $at !== null);

    // Joining something after being cleared undoes the clearance.
    asStaff($staff, 'PUT', '/staff/me/affiliation', affiliationBody(true))->assertOk();

    asStaff($staff, 'GET', '/staff/me/affiliation')
        ->assertJsonPath('data.has_affiliation', true)
        ->assertJsonPath('data.reviewed_at', null);

    expect(AffiliationDeclaration::query()->where('staff_user_id', $staff->id)->count())->toBe(1);
});

// -- privacy -----------------------------------------------------------------

it('has no route by which one member of staff reads another\'s declaration', function (): void {
    $staff = plainStaff();
    $other = plainStaff();

    asStaff($staff, 'PUT', '/staff/me/affiliation', affiliationBody(true, [
        'organization' => 'Free Students Union',
    ]))->assertOk();

    /*
     * The listing is the only endpoint that can return somebody else's, and
     * it is operator_admin's. 403, not 404: a member of staff on the admin
     * host knows the endpoint is there, and the honest answer is the role.
     */
    asStaff($other, 'GET', '/staff/affiliations')->assertForbidden();

    // And `me` can only ever mean the caller.
    $body = asStaff($other, 'GET', '/staff/me/affiliation')->assertOk()->getContent();

    expect($body)->not->toContain('Free Students Union');
});

it('stores the details encrypted, so the column cannot be read or searched', function (): void {
    $staff = plainStaff();

    asStaff($staff, 'PUT', '/staff/me/affiliation', affiliationBody(true, [
        'organization' => 'Free Students Union',
    ]))->assertOk();

    $stored = DB::connection('central')
        ->table('affiliation_declarations')
        ->where('staff_user_id', $staff->id)
        ->value('details');

    expect($stored)->toBeString()
        ->and($stored)->not->toContain('Free Students Union')
        // Not findable by anyone running SQL against the table either.
        ->and(DB::connection('central')->table('affiliation_declarations')
            ->where('details', 'like', '%Free Students Union%')->exists())->toBeFalse();
});

it('does not serialise the details when the model is cast to an array', function (): void {
    $staff = plainStaff();
    app(DeclareAffiliation::class)->handle($staff, true, ['organization' => 'Free Students Union']);

    $declaration = AffiliationDeclaration::query()->where('staff_user_id', $staff->id)->sole();

    /*
     * $hidden, so that a declaration reaching a response through some future
     * ->toArray() cannot leak. Every response in this module is built key by
     * key for the same reason; this is the backstop.
     */
    expect($declaration->toArray())->not->toHaveKey('details')
        ->and($declaration->details)->toBe(['organization' => 'Free Students Union']);
});

// -- review ------------------------------------------------------------------

it('lets an operator admin see who is waiting to be reviewed', function (): void {
    $admin = operatorAdmin();
    $one = plainStaff();
    $two = plainStaff();

    app(DeclareAffiliation::class)->handle($one, false);
    app(DeclareAffiliation::class)->handle($two, true, ['organization' => 'A union']);
    app(ReviewAffiliationDeclaration::class)->handle(
        $admin,
        AffiliationDeclaration::query()->where('staff_user_id', $one->id)->sole(),
    );

    asStaff($admin, 'GET', '/staff/affiliations')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.awaiting_review', 1);
});

it('refuses to let an operator admin review their own declaration', function (): void {
    $admin = operatorAdmin();

    asStaff($admin, 'PUT', '/staff/me/affiliation', affiliationBody(false))->assertOk();

    asStaff($admin, 'POST', "/staff/affiliations/{$admin->id}/review")
        ->assertStatus(422)
        ->assertJsonPath('type', '/problems/affiliation-self-review');
});

it('refuses a review by anyone who is not an operator admin', function (): void {
    $staff = plainStaff();
    $other = plainStaff();
    app(DeclareAffiliation::class)->handle($staff, false);

    asStaff($other, 'POST', "/staff/affiliations/{$staff->id}/review")
        ->assertStatus(403)
        ->assertJsonPath('type', '/problems/staff-not-operator-admin');
});

it('is a 404 for a review of somebody who has not declared', function (): void {
    asStaff(operatorAdmin(), 'POST', '/staff/affiliations/'.Str::uuid().'/review')->assertNotFound();
});

// -- the audit trail ---------------------------------------------------------

it('records that a declaration was made, and never what it said', function (): void {
    $staff = plainStaff();

    asStaff($staff, 'PUT', '/staff/me/affiliation', affiliationBody(true, [
        'organization' => 'Free Students Union',
        'role' => 'Ward committee member',
    ]))->assertOk();

    $event = AuditEvent::query()->where('action', DeclareAffiliation::DECLARED)->sole();

    expect($event->actor_id)->toBe($staff->id)
        ->and($event->changes['after']['has_affiliation'])->toBeTrue()
        // The one thing this must never carry (docs/05 §9.1).
        ->and($event->changes['after']['details'])->toBe('[redacted]')
        ->and(json_encode($event->changes, JSON_THROW_ON_ERROR))
        ->not->toContain('Free Students Union');
});

it('records a review against the declaration it was about', function (): void {
    $admin = operatorAdmin();
    $staff = plainStaff();

    app(DeclareAffiliation::class)->handle($staff, false);
    asStaff($admin, 'POST', "/staff/affiliations/{$staff->id}/review")->assertOk();

    $event = AuditEvent::query()->where('action', ReviewAffiliationDeclaration::REVIEWED)->sole();

    expect($event->actor_id)->toBe($admin->id)
        ->and($event->changes['after']['staff_user_id'])->toBe($staff->id);
});

// -- the host ----------------------------------------------------------------

it('is not served on the public host at all', function (): void {
    $staff = plainStaff();

    testCase()->actingAs($staff, 'staff')
        ->getJson('http://hamroward.test/api/v1/staff/me/affiliation')
        ->assertNotFound();
});
