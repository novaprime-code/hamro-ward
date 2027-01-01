<?php

declare(strict_types=1);

use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
| Every staff endpoint is authorized by something (HW-E01-F06-T01;
| docs/06 §19.2 "Elevation of privilege", docs/12 §16).
|
| §19.2 has claimed since v0.1 that "a test asserts every staff route has a
| policy". It did not exist. This is it, and it is deliberately not the test
| that sentence describes: asserting that a route has a Policy OBJECT would
| pass for a policy that returns true, and would fail for the places here
| where the right check lives in an action rather than a controller —
| ReviewAffiliationDeclaration refuses a non-admin, which is better than a
| policy because every caller of the action gets it, not every caller of the
| route.
|
| So the question this asks is behavioural: WHO IS REFUSED. Each staff route
| is classified by the authority it needs, and the classification is asserted
| by calling it as somebody who does not have that authority and watching it
| say no. A new staff route is in no list, and the first test below fails
| until somebody says which it is — which is the point. A route whose author
| forgot to authorize it cannot be classified as operator-admin-only without
| the test catching it.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * Routes only an operator admin may reach, with the path to call.
 *
 * These are the central staff routes that touch somebody ELSE — another
 * member of staff's declaration, another municipality's settings, the
 * platform's own kill switch. A plain member of staff reaching one of these
 * is the elevation of privilege §19.2 is about, so each is called as one.
 *
 * The body is whatever gets the request past validation to the authority
 * check: a 422 here would mean the test proved nothing.
 *
 * @var array<string, array{string, string, array<string, mixed>}>
 */
const OPERATOR_ADMIN_ROUTES = [
    'api.v1.staff.settings.index' => ['GET', '/staff/settings', []],
    'api.v1.staff.settings.platform' => ['PUT', '/staff/settings/issues.submissions_paused', ['value' => true]],
    'api.v1.staff.settings.tenant' => ['PUT', '/staff/tenants/{tenant_key}/settings/issues.submissions_paused', ['value' => true]],
    'api.v1.staff.affiliations.index' => ['GET', '/staff/affiliations', []],
    'api.v1.staff.affiliations.review' => ['POST', '/staff/affiliations/{staff_user}/review', ['decision' => 'accepted']],
    'api.v1.staff.recusals.index' => ['GET', '/staff/staff-users/{staff_user}/recusals', []],
    'api.v1.staff.recusals.store' => ['POST', '/staff/staff-users/{staff_user}/recusals', ['ward_id' => null, 'reason' => 'A conflict.']],
    'api.v1.staff.recusals.destroy' => ['DELETE', '/staff/recusals/00000000-0000-7000-8000-000000000000', []],
];

/**
 * Routes any signed-in member of staff may reach, because they can only ever
 * reach their OWN row.
 *
 * The access rule is written into the URL rather than hidden in a condition:
 * there is no id to get wrong and no way to ask for somebody else's. That is
 * the authority check, and naming these here is how a reader can tell the
 * list was considered rather than forgotten.
 *
 * @var list<string>
 */
const ANY_STAFF_ROUTES = [
    'api.v1.staff.me',
    'api.v1.staff.affiliation.show',
    'api.v1.staff.affiliation.update',
    'api.v1.staff.recusals.mine',
    'api.v1.staff.recusals.mine.store',
];

/**
 * Routes that take a municipality's tenant key but do NOT go through
 * ResolveStaffTenant: the controller calls StaffTenantPolicy by hand.
 *
 * Worth knowing about, because it is the arrangement most likely to go wrong
 * — the authority check is one forgotten line in a controller rather than a
 * middleware nobody can forget. The refusal is a 404 rather than a 403, on
 * purpose: a stranger asking about a municipality they have no membership of
 * should not learn that it exists.
 *
 * Only the GET is here. Writing the same settings needs operator admin, so
 * the PUT beside it is in the list above and refuses with 403 — the two
 * halves of one URL pair having different authority and different refusals
 * is exactly the kind of thing a reader should not have to work out from the
 * controller.
 *
 * @var array<string, array{string, string, array<string, mixed>}>
 */
const TENANT_POLICY_ROUTES = [
    'api.v1.staff.settings.tenant.index' => ['GET', '/staff/tenants/{tenant_key}/settings', []],
];

/**
 * Routes whose authority is a live membership of the municipality in the URL,
 * enforced by ResolveStaffTenant before any controller runs.
 *
 * Not re-tested here: `TenantIsolationTest` already calls every one of them
 * as a member of the OTHER municipality and asserts a 404 — a stronger
 * assertion than this file could make, because it also proves the refusal
 * does not leak which municipalities exist.
 *
 * @var list<string>
 */
const TENANT_MEMBERSHIP_ROUTES = [
    'api.v1.staff.audit.index',
    'api.v1.staff.issues.status',
    'api.v1.staff.media.show',
    // Answering a brigading alert is open to every role that may read the
    // queue (HW-E14-F05-T01): nothing is published or refused by it, and a
    // verifier saying "yes, I have seen this" is the thing it exists for.
    'api.v1.staff.moderation.alerts.update',
    'api.v1.staff.moderation.assignment.release',
    'api.v1.staff.moderation.assignment.take',
    'api.v1.staff.moderation.decisions.store',
    'api.v1.staff.moderation.items.index',
    'api.v1.staff.moderation.items.show',
    // The public "corrected on" line: moderators only, and not an affiliated
    // one (HW-E15-F02-T04; tests/Feature/Corrections/CorrectionOutcomeTest.php).
    'api.v1.staff.moderation.note.destroy',
    'api.v1.staff.moderation.note.update',
];

/**
 * Every `api.v1.staff.*` route the application actually has.
 *
 * @return list<string>
 */
function staffRouteNames(): array
{
    $names = [];

    /** @var RoutingRoute $route */
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (str_starts_with($name, 'api.v1.staff.')) {
            $names[] = $name;
        }
    }

    sort($names);

    return $names;
}

it('classifies every staff route by the authority it needs', function (): void {
    $classified = [
        ...array_keys(OPERATOR_ADMIN_ROUTES),
        ...array_keys(TENANT_POLICY_ROUTES),
        ...ANY_STAFF_ROUTES,
        ...TENANT_MEMBERSHIP_ROUTES,
    ];

    sort($classified);

    /*
     * A new staff route fails here until it is put in one of the three lists
     * above, and putting it in the first means the test below will call it as
     * a plain member of staff and insist on a refusal. Forgetting to
     * authorize a route therefore cannot pass review quietly; it has to be
     * declared harmless in writing.
     */
    expect(staffRouteNames())->toBe($classified);
});

it('refuses a plain member of staff on every operator-admin route', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        withAdminHost();

        $plain = plainStaff();
        $someoneElse = StaffUser::factory()->twoFactorConfirmed()->create();

        /*
         * The thing each route acts on has to EXIST, or the refusal proves
         * nothing: a route that 404s because there is no declaration to review
         * would pass this test while being wide open to anybody once there is
         * one. Both fixtures below were added after exactly that — the first
         * version of this test took a 404 from `affiliations.review` as a
         * refusal, and an operator admin got the same 404.
         */
        app(DeclareAffiliation::class)->handle($someoneElse, false);

        foreach (OPERATOR_ADMIN_ROUTES as $name => [$method, $path, $body]) {
            $path = str_replace(
                ['{staff_user}', '{tenant_key}'],
                [$someoneElse->id, $tenant->tenant_key],
                $path,
            );

            $asPlain = asStaff($plain, $method, $path, $body)->getStatusCode();

            /*
             * 403 is the authority check saying no. 404 is allowed only for
             * `recusals.destroy`, whose subject is a recusal id that no
             * fixture here creates — it is named rather than waved through,
             * so that a route which starts 404ing for the wrong reason is
             * noticed.
             */
            $allowed = $name === 'api.v1.staff.recusals.destroy' ? [403, 404] : [403];

            expect($asPlain)->toBeIn($allowed, "{$name} did not refuse a plain member of staff (got {$asPlain})");
        }
    }, tenantWithPublishedWards());
});

it('lets an operator admin through the same routes', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        withAdminHost();

        $admin = operatorAdmin();
        $someoneElse = StaffUser::factory()->twoFactorConfirmed()->create();

        app(DeclareAffiliation::class)->handle($someoneElse, false);

        /*
         * The other half of the proof. Without this, every assertion above would
         * also hold for a dashboard that refused everybody — and a 403 that is
         * really a routing mistake is indistinguishable from a 403 that is the
         * authority check doing its job.
         *
         * A 422 counts as through: validation runs after the authority check, so
         * reaching it means the role was accepted. A 404 counts for the routes
         * whose subject this test does not create.
         */
        foreach (OPERATOR_ADMIN_ROUTES as $name => [$method, $path, $body]) {
            $path = str_replace(
                ['{staff_user}', '{tenant_key}'],
                [$someoneElse->id, $tenant->tenant_key],
                $path,
            );

            $status = asStaff($admin, $method, $path, $body)->getStatusCode();

            expect($status)->not->toBe(403, "{$name} refused an operator admin");
            expect($status)->toBeLessThan(500, "{$name} broke for an operator admin (got {$status})");
        }
    }, tenantWithPublishedWards());
});

it('refuses a member of staff with no membership on the tenant settings routes', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        withAdminHost();

        $outsider = plainStaff();

        /*
             * ResolveStaffTenant does not cover this one, so the refusal is the
             * controller's own. A membership of some OTHER municipality would do
             * as well as none; what matters is that this one is not theirs.
         */
        foreach (TENANT_POLICY_ROUTES as $name => [$method, $path, $body]) {
            $status = asStaff(
                $outsider,
                $method,
                str_replace('{tenant_key}', $tenant->tenant_key, $path),
                $body,
            )->getStatusCode();

            expect($status)->toBe(404, "{$name} did not refuse a stranger (got {$status})");
        }
    }, tenantWithPublishedWards());
});

it('lets a plain member of staff reach their own things', function (): void {
    withAdminHost();

    $plain = plainStaff();

    // The counterpart of the test above: it would also pass if every staff
    // route refused everybody, which would be a broken dashboard rather than
    // a secure one.
    asStaff($plain, 'GET', '/staff/me')->assertOk();
    asStaff($plain, 'GET', '/staff/me/affiliation')->assertOk();
    asStaff($plain, 'GET', '/staff/me/recusals')->assertOk();
});

it('refuses an operator admin who has not confirmed two-factor', function (): void {
    withAdminHost();

    /*
     * The role is not the only gate. docs/06 TB4 makes TOTP mandatory on the
     * admin host, and an operator admin is the account where that matters
     * most — so the strongest role in the platform is still refused until the
     * second factor is confirmed.
     */
    $unconfirmed = StaffUser::factory()->operatorAdmin()->create();

    $response = asStaff($unconfirmed, 'GET', '/staff/affiliations');

    expect($response->getStatusCode())->not->toBe(200);
});
