<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Staff\Actions\AddRecusal;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\RemoveRecusal;
use App\Modules\Staff\Enums\RecusalScope;
use App\Modules\Staff\Models\Recusal;
use App\Modules\Staff\Support\StaffAffiliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Recusals (HW-E13-F01-T04; D-002 rule 4, docs/01 §8.2).
| Acceptance criteria:
|   - nobody moderates or verifies content about their own party, candidates
|     or relatives, and the system can answer "is this person recused?"
|   - a person may recuse themselves; only an operator admin may lift one
|   - the reason is private, because it names somebody with no account here
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
});

/** @return array<string, mixed> */
function recusalBody(string $scope, string $id, ?string $reason = null): array
{
    return array_filter([
        'scope' => $scope,
        'scope_id' => $id,
        'reason' => $reason,
    ], fn ($value): bool => $value !== null);
}

// -- recusing yourself -------------------------------------------------------

it('lets a member of staff recuse themselves without asking anyone', function (): void {
    $staff = plainStaff();
    $person = (string) Str::uuid();

    asStaff($staff, 'POST', '/staff/me/recusals', recusalBody('person', $person, 'The ward chair is my brother-in-law.'))
        ->assertCreated()
        ->assertJsonPath('data.0.scope', 'person')
        ->assertJsonPath('data.0.scope_id', $person)
        ->assertJsonPath('data.0.has_reason', true);

    asStaff($staff, 'GET', '/staff/me/recusals')->assertOk()->assertJsonCount(1, 'data');
});

it('never returns the reason, only that there is one', function (): void {
    $staff = plainStaff();

    $response = asStaff($staff, 'POST', '/staff/me/recusals', recusalBody(
        'person',
        (string) Str::uuid(),
        'The ward chair is my brother-in-law.',
    ))->assertCreated();

    expect($response->getContent())->not->toContain('brother-in-law');

    expect(asStaff($staff, 'GET', '/staff/me/recusals')->getContent())
        ->not->toContain('brother-in-law');
});

it('stores the reason encrypted', function (): void {
    $staff = plainStaff();

    app(AddRecusal::class)->handle($staff, $staff, RecusalScope::Person, (string) Str::uuid(), 'My brother-in-law.');

    $stored = DB::connection('central')->table('recusals')->where('staff_user_id', $staff->id)->value('reason');

    expect($stored)->toBeString()->and($stored)->not->toContain('brother-in-law');
});

it('treats the same subject recused twice as one recusal', function (): void {
    $staff = plainStaff();
    $party = (string) Str::uuid();

    asStaff($staff, 'POST', '/staff/me/recusals', recusalBody('party', $party))->assertCreated();
    asStaff($staff, 'POST', '/staff/me/recusals', recusalBody('party', $party))->assertCreated();

    expect(Recusal::query()->where('staff_user_id', $staff->id)->count())->toBe(1);
});

it('refuses a scope that is not one of the three', function (): void {
    asStaff(plainStaff(), 'POST', '/staff/me/recusals', recusalBody('ward_office', (string) Str::uuid()))
        ->assertStatus(422);
});

// -- the operator admin's side ----------------------------------------------

it('lets an operator admin recuse somebody else', function (): void {
    $admin = operatorAdmin();
    $staff = plainStaff();
    $party = (string) Str::uuid();

    asStaff($admin, 'POST', "/staff/staff-users/{$staff->id}/recusals", recusalBody('party', $party))
        ->assertCreated()
        ->assertJsonPath('data.0.scope_id', $party);

    asStaff($admin, 'GET', "/staff/staff-users/{$staff->id}/recusals")->assertOk()->assertJsonCount(1, 'data');
});

it('refuses to let one member of staff recuse another', function (): void {
    $staff = plainStaff();
    $other = plainStaff();

    asStaff($staff, 'POST', "/staff/staff-users/{$other->id}/recusals", recusalBody('party', (string) Str::uuid()))
        ->assertStatus(403)
        ->assertJsonPath('type', '/problems/staff-not-operator-admin');

    expect(Recusal::query()->count())->toBe(0);
});

it('refuses to let one member of staff read another\'s recusals', function (): void {
    $staff = plainStaff();
    $other = plainStaff();

    asStaff($staff, 'GET', "/staff/staff-users/{$other->id}/recusals")->assertStatus(403);
});

it('lets only an operator admin lift a recusal', function (): void {
    $admin = operatorAdmin();
    $staff = plainStaff();

    $recusal = app(AddRecusal::class)->handle($staff, $staff, RecusalScope::Party, (string) Str::uuid());

    /*
     * The asymmetry that matters: taking on a restriction needs nobody's
     * permission, and taking one off is the move that reaches the content
     * D-002 kept this person away from.
     */
    asStaff($staff, 'DELETE', "/staff/recusals/{$recusal->id}")->assertStatus(403);
    expect(Recusal::query()->whereKey($recusal->id)->exists())->toBeTrue();

    asStaff($admin, 'DELETE', "/staff/recusals/{$recusal->id}")->assertOk()->assertJsonCount(0, 'data');
    expect(Recusal::query()->whereKey($recusal->id)->exists())->toBeFalse();
});

it('is a 404 for a recusal that is not there', function (): void {
    asStaff(operatorAdmin(), 'DELETE', '/staff/recusals/'.Str::uuid())->assertNotFound();
});

// -- what the moderation code will ask --------------------------------------

it('answers whether a person is recused from a subject', function (): void {
    $staff = plainStaff();
    $party = (string) Str::uuid();
    $ward = (string) Str::uuid();
    $elsewhere = (string) Str::uuid();

    app(AddRecusal::class)->handle($staff, $staff, RecusalScope::Party, $party);

    $affiliation = app(StaffAffiliation::class);

    expect($affiliation->isRecusedFrom($staff, ['party' => [$party], 'admin_unit' => [$ward]]))->toBeTrue()
        // A different party and a ward they were never recused from.
        ->and($affiliation->isRecusedFrom($staff, ['party' => [$elsewhere], 'admin_unit' => [$ward]]))->toBeFalse()
        // The scope has to match too: the same id under another scope is not it.
        ->and($affiliation->isRecusedFrom($staff, ['person' => [$party]]))->toBeFalse();
});

it('matches nothing when a subject has no related ids at all', function (): void {
    $staff = plainStaff();
    app(AddRecusal::class)->handle($staff, $staff, RecusalScope::Party, (string) Str::uuid());

    /*
     * A report about nobody and no party — most reports — must not come back
     * as recused. An empty `where` in SQL matches every row, which would
     * block all moderation, so the query guards against it.
     */
    expect(app(StaffAffiliation::class)->isRecusedFrom($staff, []))->toBeFalse()
        ->and(app(StaffAffiliation::class)->isRecusedFrom($staff, ['party' => [], 'person' => []]))->toBeFalse();
});

it('keeps one person\'s recusals clear of another\'s', function (): void {
    $staff = plainStaff();
    $other = plainStaff();
    $party = (string) Str::uuid();

    app(AddRecusal::class)->handle($staff, $staff, RecusalScope::Party, $party);

    expect(app(StaffAffiliation::class)->isRecusedFrom($other, ['party' => [$party]]))->toBeFalse();
});

// -- cross-affiliation confirmation (D-002 rule 3) --------------------------

it('accepts an unaffiliated confirmer for an affiliated decision', function (): void {
    $decider = plainStaff();
    $confirmer = plainStaff();

    app(DeclareAffiliation::class)->handle($decider, true, ['party_id' => (string) Str::uuid()]);
    app(DeclareAffiliation::class)->handle($confirmer, false);

    expect(app(StaffAffiliation::class)->mayConfirm($confirmer, $decider))->toBeTrue();
});

it('accepts a confirmer from a different party', function (): void {
    $decider = plainStaff();
    $confirmer = plainStaff();

    app(DeclareAffiliation::class)->handle($decider, true, ['party_id' => (string) Str::uuid()]);
    app(DeclareAffiliation::class)->handle($confirmer, true, ['party_id' => (string) Str::uuid()]);

    expect(app(StaffAffiliation::class)->mayConfirm($confirmer, $decider))->toBeTrue();
});

it('refuses a confirmer from the same party', function (): void {
    $decider = plainStaff();
    $confirmer = plainStaff();
    $party = (string) Str::uuid();

    app(DeclareAffiliation::class)->handle($decider, true, ['party_id' => $party]);
    app(DeclareAffiliation::class)->handle($confirmer, true, ['party_id' => $party]);

    expect(app(StaffAffiliation::class)->mayConfirm($confirmer, $decider))->toBeFalse();
});

it('fails closed on an affiliation that named no party, and on nobody at all', function (): void {
    $decider = plainStaff();
    $vague = plainStaff();
    $undeclared = plainStaff();

    app(DeclareAffiliation::class)->handle($decider, true, ['party_id' => (string) Str::uuid()]);
    // An affiliation with an organisation but no party: it could be the same one.
    app(DeclareAffiliation::class)->handle($vague, true, ['organization' => 'A students union']);

    $affiliation = app(StaffAffiliation::class);

    expect($affiliation->mayConfirm($vague, $decider))->toBeFalse()
        ->and($affiliation->mayConfirm($undeclared, $decider))->toBeFalse()
        // And nobody confirms their own decision.
        ->and($affiliation->mayConfirm($decider, $decider))->toBeFalse();
});

// -- the audit trail ---------------------------------------------------------

it('audits adding and lifting a recusal, without the reason', function (): void {
    $admin = operatorAdmin();
    $staff = plainStaff();

    $recusal = app(AddRecusal::class)->handle($staff, $staff, RecusalScope::Person, (string) Str::uuid(), 'My brother-in-law.');
    app(RemoveRecusal::class)->handle($admin, $recusal);

    $added = AuditEvent::query()->where('action', AddRecusal::ADDED)->sole();
    $removed = AuditEvent::query()->where('action', RemoveRecusal::REMOVED)->sole();

    expect($added->changes['after']['self_declared'])->toBeTrue()
        ->and($added->changes['after']['reason'])->toBe('[redacted]')
        ->and(json_encode($added->changes, JSON_THROW_ON_ERROR))->not->toContain('brother-in-law')
        // The removal says what was lifted, so the trail reads on its own.
        ->and($removed->actor_id)->toBe($admin->id)
        ->and($removed->changes['before']['staff_user_id'])->toBe($staff->id);
});
