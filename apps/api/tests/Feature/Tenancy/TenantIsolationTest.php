<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Audit\Models\TenantAuditEvent;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Imports\Support\ImportContext;
use App\Modules\Issues\Enums\IssueLanguage;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Offices\Models\OfficeHolding;
use App\Modules\Offices\Models\Person;
use App\Modules\Offices\Models\Vacancy;
use App\Modules\Offices\Models\WardOffice;
use App\Modules\Provenance\Models\TenantSource;
use App\Modules\Staff\Http\Middleware\ResolveStaffTenant;
use App\Modules\Tenancy\Events\TenancyInitialized;
use App\Modules\Tenancy\Http\Middleware\ResolveTenant;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\WriteTenantProbeJob;

/*
| TenantIsolationTest (HW-E29-F03-T03, NFR-SEC-07, docs/12 §16).
|
| Two municipalities, each loaded through the importer with its own people,
| party, seats, vacancy, ward office and local document, all verified. Every
| tenant-scoped endpoint is then asked about each municipality in turn, and
| the answer must carry nothing from the other one — and every id belonging to
| the other must 404 when asked for through this one's address.
|
| The suite also fails when an endpoint is added without being classified
| here. Isolation that is tested only for the endpoints that existed when the
| test was written stops being a property of the system the first time
| somebody adds a route.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * Read endpoints that resolve a tenant, and so must be proven isolated
 * below: each is asked about both municipalities in ownRequests().
 */
const TENANT_ROUTES = [
    'api.v1.evidence.show',
    'api.v1.local-levels.show',
    'api.v1.persons.show',
    'api.v1.wards.issues.form',
    'api.v1.wards.issues.index',
    'api.v1.wards.issues.show',
    'api.v1.wards.show',
];

/**
 * Writes that resolve a tenant. Listed apart because ownRequests() asks for
 * every URL with GET and expects 200: a POST cannot be exercised that way,
 * and one proven by a GET would not be proven at all.
 *
 * Listed here is not an exemption from being proven isolated, only from
 * being proven by the loop. Each one names where that proof lives, and a
 * route added without such a test is a route nobody is checking:
 *
 *   api.v1.wards.issues.store  its own assertion further down.
 *   api.v1.uploads.store       tests/Feature/Media/UploadTest.php — "keeps
 *                              one municipality's photographs out of
 *                              another's": the row lands in the uploading
 *                              municipality's database and the object key
 *                              under its own prefix.
 *   api.v1.corrections.store   tests/Feature/Corrections/SubmitCorrectionTest
 *                              .php — "ignores a subject the page URL names
 *                              in another municipality": the correction
 *                              lands in the municipality named in the URL,
 *                              and a report code from the other one resolves
 *                              to no subject rather than being looked up
 *                              there.
 */
const TENANT_WRITE_ROUTES = [
    'api.v1.corrections.store',
    'api.v1.uploads.store',
    'api.v1.wards.issues.store',
];

/**
 * Endpoints that open a tenant they resolve THEMSELVES, with no middleware to
 * give them away (`HW-E11-F02-T03`).
 *
 * The first of them is why this list exists: /api/v1/issues/{code} takes
 * a tracking code and no path, because the code's first four characters are
 * the start of the tenant key. Having no ResolveTenant on it, the classifier
 * below would file it as central — "cannot leak a tenant's rows because it
 * never opens one" — which would be exactly wrong, and wrong silently.
 *
 * Listed here is not an exemption from being proven isolated. The loop cannot
 * cover it, because its URL names no municipality and so is not built from
 * `$own`; the proof is "answers a tracking code from its own municipality
 * only" further down, which asks each municipality's code of the API while
 * the other municipality is live and holds a report of its own.
 */
const SELF_RESOLVING_TENANT_ROUTES = [
    'api.v1.issues.show',
    /*
     * A citizen's own report, by the same tracking code (`HW-E30-F03-T01`).
     * It opens the municipality the code names and checks `reporter_user_id`
     * THERE, so it is tenant-scoped for exactly the same reason — and its own
     * proof is in tests/Feature/Accounts/MyIssuesTest.php, "it refuses one
     * citizen another citizen's report in the same municipality" and "it
     * keeps each municipality's reports to their own reporter".
     */
    'api.v1.me.issues.show',
    /*
     * An appeal against a refusal, through the same lookup. Proof in
     * tests/Feature/Accounts/AppealTest.php, "answers 404 for somebody
     * else's report".
     */
    'api.v1.me.issues.appeal',
    /*
     * One photograph of a citizen's own report, by the same tracking code
     * (`HW-E12-F01-T03`). Tenant-scoped for the same reason and proved the
     * same way: it opens the municipality the code names, checks
     * `reporter_user_id` there AND that the photograph belongs to that
     * report, so a code of one's own cannot reach somebody else's picture.
     * Its proof is in tests/Feature/Media/IssuePhotographTest.php, "it
     * serves a pending photograph to its own reporter and 404s for another
     * citizen".
     */
    'api.v1.me.issues.photo',
    /*
     * A reader's flag or confirmation, by the same code. Proof in
     * tests/Feature/Issues/ReaderActionsTest.php — "writes into the
     * municipality the code names and no other".
     */
    'api.v1.issues.flags.store',
    'api.v1.issues.confirmations.store',
];

/**
 * Staff endpoints that open a tenant through ResolveStaffTenant instead of
 * ResolveTenant (`HW-E14-F01-T03`).
 *
 * A separate middleware, so a separate list — and the classifier below counts
 * BOTH as tenant-scoped, because what makes a route tenant-scoped is that it
 * opens a municipality's database, not which class did the opening. Before
 * this list existed these seven routes were classified as central, which was
 * the most dangerous shape the mistake could take: seven routes reading one
 * municipality's reports while the suite that exists to catch cross-tenant
 * leaks counted them as touching no tenant at all.
 *
 * None can be exercised by ownRequests(): each needs a staff session on the
 * admin host and a live membership in that municipality. Their isolation is
 * proven in tests/Feature/Moderation/StaffModerationApiTest.php —
 * "it answers 404 to staff of another municipality, so one cannot map the
 * other", "it keeps one municipality out of another municipality trail", and
 * "it serves each municipality its own queue and none of the other's".
 */
const STAFF_TENANT_ROUTES = [
    'api.v1.staff.audit.index',
    'api.v1.staff.media.show',
    'api.v1.staff.issues.status',
    // Isolation proven in tests/Feature/Moderation/ReportVelocityTest.php —
    // "it answers 404 to staff of another municipality reaching for an alert".
    'api.v1.staff.moderation.alerts.update',
    'api.v1.staff.moderation.assignment.release',
    'api.v1.staff.moderation.assignment.take',
    'api.v1.staff.moderation.decisions.store',
    'api.v1.staff.moderation.items.index',
    'api.v1.staff.moderation.items.show',
    // tests/Feature/Corrections/CorrectionOutcomeTest.php, "keeps a note
    // inside its own municipality".
    'api.v1.staff.moderation.note.destroy',
    'api.v1.staff.moderation.note.update',
];

/**
 * Endpoints that read central data only. They cannot leak a tenant's rows
 * because they never open one — which is asserted, not assumed.
 */
const CENTRAL_ROUTES = [
    'api.v1.health',
    'api.v1.local-levels.index',
    'api.v1.me',
    /*
     * Leaving, and taking the data with you (HW-E30-F03-T03, docs/12 §15).
     *
     * Both are central, and both are here for a reason worth stating. The
     * export reads central's index of the citizen's own reports rather than
     * asking each municipality, for the same reason the list does: §4.4
     * forbids walking the tenant databases in a request handler. The
     * DELETE is central because the erasure that has to reach every
     * municipality is deliberately NOT done in the request -- it becomes
     * rows in account_deletion_tenants for a background drain, so that a
     * municipality being down cannot fail a citizen's request to leave.
     *
     * So "never opens a tenant" is the correct classification AND the thing
     * that makes the feature work, which is the opposite of the trap the
     * self-resolving list exists for.
     */
    'api.v1.me.destroy',
    'api.v1.me.export',
    /*
     * The LIST of a citizen's own reports is central, and that is the whole
     * point of `user_issue_index` (`HW-E30-F03-T01`, docs/12 §14): one
     * account reports in several municipalities, and looping over them in a
     * request handler is prohibited (docs/12 §4.4). Its sibling
     * `api.v1.me.issues.show` is in SELF_RESOLVING_TENANT_ROUTES above —
     * the two halves of one screen, deliberately on opposite sides of this
     * boundary.
     */
    'api.v1.me.issues.index',
    /*
     * Saved wards are central: a citizen's wards span municipalities by
     * design, which is the reason the account lives in the central database
     * at all (docs/12 §13). These never open a tenant — `open` is answered
     * from the central tenants registry, not from inside one.
     */
    'api.v1.me.wards.destroy',
    'api.v1.me.wards.index',
    'api.v1.me.wards.primary',
    'api.v1.me.wards.store',
    'api.v1.published-paths',
    'api.v1.search',
    /*
     * Affiliation declarations and recusals are central because an
     * affiliation is a fact about a person, not about a municipality, and the
     * D-002 checks have to hold in every tenant at once (docs/12 §11.5).
     * A moderator working in two municipalities declares once.
     */
    'api.v1.staff.affiliation.show',
    'api.v1.staff.affiliation.update',
    'api.v1.staff.affiliations.index',
    'api.v1.staff.affiliations.review',
    'api.v1.staff.me',
    'api.v1.staff.recusals.destroy',
    'api.v1.staff.recusals.index',
    'api.v1.staff.recusals.mine',
    'api.v1.staff.recusals.mine.store',
    'api.v1.staff.recusals.store',
    /*
     * Settings are reached by tenant key, not by a public slug path, so none
     * of these routes runs ResolveTenant — pausing a municipality must not
     * depend on it being published and reachable. ChangeSetting opens the
     * tenant itself to write the row, which SubmissionKillSwitchTest proves
     * lands in that municipality's database and in no other, and the tenant
     * read opens it itself for the same reason (ReportingScopeTest asserts
     * that one municipality's override is invisible from the other's).
     */
    'api.v1.staff.settings.index',
    'api.v1.staff.settings.platform',
    'api.v1.staff.settings.tenant',
    'api.v1.staff.settings.tenant.index',
];

/**
 * One municipality's sheet. Every name, address and reference carries the
 * label, so a leak shows up as the other label appearing where it should not.
 *
 * @return array<string, list<array<string, string>>>
 */
function isolationSheet(string $path, string $label): array
{
    $title = ucfirst($label);
    $verifiers = ['verified_by_name' => 'Asha Example', 'reviewed_by_name' => 'Bikash Sample', 'verified_on' => '2026-10-02'];

    return [
        'sources.csv' => [
            ['source_ref' => "{$label}-results", 'source_type_key' => 'media', 'title' => "{$title}results notice", 'url' => "https://news.example/{$label}-results", 'retrieved_at' => '2026-10-01'],
            ['source_ref' => "{$label}-notice", 'source_type_key' => 'ward_office', 'title' => "{$title}ward notice", 'url' => "https://{$label}.example/notice", 'retrieved_at' => '2026-10-01'],
        ],
        'parties.csv' => [
            ['party_ref' => "{$label}-party", 'name_en' => "{$title}party", 'source_ref' => "{$label}-results"],
        ],
        'persons.csv' => [
            ['person_ref' => "{$label}-p1", 'full_name_en' => "{$title}name Chair", 'source_ref' => "{$label}-results"],
        ],
        'office_holdings.csv' => [
            ['person_ref' => "{$label}-p1", 'position_key' => 'ward_chair', 'constituency_path' => "{$path}/1", 'start_date' => '2022-05-30', 'party_ref' => "{$label}-party", 'source_ref' => "{$label}-results", 'field_sources' => "party_ref:{$label}-results"],
        ],
        'vacancies.csv' => [
            ['position_key' => 'ward_member_dalit_woman', 'constituency_path' => "{$path}/1", 'vacant_from' => '2022-05-30', 'reason' => 'no_candidate', 'source_ref' => "{$label}-results"],
        ],
        'ward_offices.csv' => [
            ['ward_path' => "{$path}/1", 'address_en' => "{$title} ward office", 'email' => "ward1@{$label}.example", 'source_ref' => "{$label}-notice"],
        ],
        'verifications.csv' => [
            ['source_ref' => "{$label}-results", 'subject_ref' => "person:{$label}-p1", ...$verifiers],
            ['source_ref' => "{$label}-results", 'subject_ref' => "party:{$label}-party", ...$verifiers],
            ['source_ref' => "{$label}-results", 'subject_ref' => "office_holding:{$label}-p1|ward_chair|{$path}/1|1|2022-05-30", ...$verifiers],
            ['source_ref' => "{$label}-results", 'subject_ref' => "vacancy:ward_member_dalit_woman|{$path}/1|1|2022-05-30", ...$verifiers],
            ['source_ref' => "{$label}-notice", 'subject_ref' => "ward_office:{$path}/1", ...$verifiers],
        ],
    ];
}

/**
 * Everything that identifies one municipality's data: the ids a request could
 * name, and the strings that would show up in a response that leaked them.
 *
 * @return array{path: string, label: string, person_slug: string, issue_public_id: string, ids: array<string, string>, markers: list<string>}
 */
function isolationFixture(Tenant $tenant, string $label): array
{
    $path = tenantPath($tenant);

    publishAncestorsOf($tenant);

    expect(runImport(sheet(isolationSheet($path, $label)), ['--tenant' => $path]))->toBe(0);

    $personId = ImportContext::id('person', "{$label}-p1");

    $ids = inTenant($tenant, fn (): array => [
        'office_holding' => (string) OfficeHolding::query()->value('id'),
        'vacancy' => (string) Vacancy::query()->value('id'),
        'ward_office' => (string) WardOffice::query()->value('id'),
        'admin_unit' => (string) TenantAdminUnit::query()->where('slug_path', "{$path}/1")->value('id'),
        'person' => $personId,
        'party' => ImportContext::id('party', "{$label}-party"),
        'local_source' => (string) TenantSource::query()->value('id'),
    ]);

    $personSlug = (string) Person::query()->whereKey($personId)->value('slug');

    /*
     * One approved citizen report (HW-E11-F01-T03). Reports are the first
     * thing in a tenant database written by a member of the public rather
     * than by an import, and their text names streets and people — so a leak
     * here is worse than a leak of a published seat. The title carries the
     * label, and the tracking code is a marker too: it must not resolve
     * under the other municipality's address.
     */
    $report = inTenant($tenant, function () use ($tenant, $label, $path): Issue {
        $ward = TenantAdminUnit::query()->where('slug_path', "{$path}/1")->firstOrFail();

        $issue = Issue::query()->create([
            'public_id' => IssuePublicId::generate($tenant->tenant_key),
            'ward_id' => $ward->id,
            'category_key' => 'drainage',
            'title' => ucfirst($label).'drain by the school',
            'description' => 'The drain has overflowed onto the road since Tuesday.',
            'language' => IssueLanguage::En,
            'reporter_relationship' => ReporterRelationship::PermanentAddress,
            'client_fingerprint' => hash('sha256', $label),
            'moderation_state' => ModerationState::Approved,
            'published_at' => now(),
        ]);

        IssueStatusEvent::query()->create([
            'issue_id' => $issue->id,
            'from_status' => null,
            'to_status' => LifecycleStatus::Open,
        ]);

        return $issue;
    });

    return [
        'path' => $path,
        'label' => $label,
        'person_slug' => $personSlug,
        'issue_public_id' => $report->public_id,
        'ids' => $ids,
        'markers' => [
            $path,
            $personSlug,
            ucfirst($label).'name',
            ucfirst($label).'party',
            ucfirst($label).' ward office',
            ucfirst($label).'drain',
            $report->public_id,
            "{$label}.example",
            ...array_values($ids),
        ],
    ];
}

/**
 * Every request a visitor could make about one municipality, through its own
 * address, keyed by route name.
 *
 * @param  array{path: string, person_slug: string, issue_public_id: string, ids: array<string, string>}  $own
 * @return array<string, list<string>>
 */
function ownRequests(array $own): array
{
    $evidence = array_map(
        fn (string $type): string => "/api/v1/evidence/{$own['path']}/{$type}/{$own['ids'][$type]}",
        ['office_holding', 'vacancy', 'ward_office', 'admin_unit', 'person', 'party'],
    );

    return [
        'api.v1.local-levels.show' => ["/api/v1/local-levels/{$own['path']}"],
        'api.v1.wards.show' => ["/api/v1/wards/{$own['path']}/1", "/api/v1/wards/{$own['path']}/2"],
        'api.v1.persons.show' => ["/api/v1/persons/{$own['path']}/{$own['person_slug']}"],
        'api.v1.evidence.show' => $evidence,
        'api.v1.wards.issues.index' => ["/api/v1/wards/{$own['path']}/1/issues"],
        'api.v1.wards.issues.show' => ["/api/v1/wards/{$own['path']}/1/issues/{$own['issue_public_id']}"],
        'api.v1.wards.issues.form' => ["/api/v1/wards/{$own['path']}/1/issues/new"],
    ];
}

/**
 * Builds both municipalities and runs the assertion once in each direction:
 * A asked about with B as the outsider, then B with A.
 *
 * @param  Closure(array<string, mixed>, array<string, mixed>, Tenant, Tenant): void  $assert
 */
function acrossTwoMunicipalities(Closure $assert): void
{
    withTenantDatabase(function (Tenant $alpha) use ($assert): void {
        withTenantDatabase(function (Tenant $beta) use ($alpha, $assert): void {
            $a = isolationFixture($alpha, 'alpha');
            $b = isolationFixture($beta, 'beta');

            $assert($a, $b, $alpha, $beta);
            $assert($b, $a, $beta, $alpha);
        }, tenantWithPublishedWards());
    }, tenantWithPublishedWards());
}

// -- every endpoint is classified ------------------------------------------------

it('classifies every API route as tenant-scoped or central', function (): void {
    $tenant = [];
    $central = [];

    /** @var RoutingRoute $route */
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (! str_starts_with($name, 'api.v1.')) {
            continue;
        }

        $middleware = $route->gatherMiddleware();

        /*
         * Either middleware opens a municipality's database, so either makes
         * the route tenant-scoped. Splitting on ResolveTenant alone would let
         * a staff endpoint that reads a tenant be filed as central.
         */
        in_array(ResolveTenant::class, $middleware, true)
        || in_array(ResolveStaffTenant::class, $middleware, true)
        // No middleware opens this one; its controller does. The list says so
        // out loud, which is the only way a reader of this file can tell.
        || in_array($name, SELF_RESOLVING_TENANT_ROUTES, true)
            ? $tenant[] = $name
            : $central[] = $name;
    }

    sort($tenant);
    sort($central);

    // A new endpoint fails here until it is added to one list — and, if it
    // opens a tenant, either to ownRequests() so the assertions below cover
    // it, or to TENANT_WRITE_ROUTES naming the test that does.
    $classified = [
        ...TENANT_ROUTES,
        ...TENANT_WRITE_ROUTES,
        ...STAFF_TENANT_ROUTES,
        ...SELF_RESOLVING_TENANT_ROUTES,
    ];
    sort($classified);

    expect($tenant)->toBe($classified)
        ->and($central)->toBe(CENTRAL_ROUTES);
});

// -- tenant endpoints -------------------------------------------------------------

it('answers each municipality with its own data and nothing of the other', function (): void {
    acrossTwoMunicipalities(function (array $own, array $other): void {
        $requests = ownRequests($own);

        expect(array_keys($requests))->toEqualCanonicalizing(TENANT_ROUTES);

        foreach ($requests as $route => $urls) {
            foreach ($urls as $url) {
                // Re-encoded unescaped: Laravel writes "/" as "\/" and Devanagari
                // as \u escapes, and a marker that cannot match proves nothing.
                $body = json_encode(
                    $this->getJson($url)->assertOk()->json(),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                );

                // The request reached the right municipality…
                expect($body)->toContain(match ($route) {
                    // Evidence can be empty (a ward nobody has cited yet), so
                    // the proof it answered is that it names the subject asked for.
                    'api.v1.evidence.show' => basename($url),
                    'api.v1.persons.show' => ucfirst($own['label']).'name',
                    // A report carries no slug path — a ward number and the
                    // report itself — so its own title is the proof.
                    'api.v1.wards.issues.index',
                    'api.v1.wards.issues.show' => ucfirst($own['label']).'drain',
                    default => $own['path'],
                });

                // …and said nothing about the other one.
                foreach ($other['markers'] as $marker) {
                    expect($body)->not->toContain($marker);
                }
            }
        }
    });
});

it('writes a citizen\'s report into the municipality its URL names, and nowhere else', function (): void {
    acrossTwoMunicipalities(function (array $own, array $other, Tenant $ownTenant, Tenant $otherTenant): void {
        $user = User::factory()->create();

        $receipt = sendReport($user, $own['path'], 1, ['title' => 'A report for one municipality only'])
            ->assertCreated()
            ->json('data.public_id');

        // The code names the municipality it was filed in, before anything is
        // looked up (docs/12 §6, D-031).
        expect($receipt)->toStartWith(substr($ownTenant->tenant_key, 0, 4).'-');

        $here = inTenant($ownTenant, fn () => Issue::query()->pluck('public_id')->all());
        $there = inTenant($otherTenant, fn () => Issue::query()->pluck('public_id')->all());

        expect($here)->toContain($receipt)
            ->and($there)->not->toContain($receipt);

        // And it is not readable through the other municipality's address,
        // even once approved — the code alone is not an address.
        inTenant($ownTenant, fn () => Issue::query()->where('public_id', $receipt)->update([
            'moderation_state' => ModerationState::Approved->value,
            'published_at' => now(),
        ]));

        testCase()->getJson("/api/v1/wards/{$own['path']}/1/issues/{$receipt}")->assertOk();
        testCase()->getJson("/api/v1/wards/{$other['path']}/1/issues/{$receipt}")->assertNotFound();
    });
});

it('refuses every id of one municipality through the other one\'s address', function (): void {
    acrossTwoMunicipalities(function (array $own, array $other): void {
        $this->getJson("/api/v1/persons/{$own['path']}/{$other['person_slug']}")->assertNotFound();

        foreach (['office_holding', 'vacancy', 'ward_office', 'admin_unit', 'person'] as $type) {
            $this->getJson("/api/v1/evidence/{$own['path']}/{$type}/{$other['ids'][$type]}")
                ->assertNotFound();
        }

        // A party is national: the same party stands in every municipality,
        // and its evidence is the same under any of their addresses. Stated
        // here so that changing it is a decision rather than a regression.
        $this->getJson("/api/v1/evidence/{$own['path']}/party/{$other['ids']['party']}")->assertOk();

        // A report's tracking code is not a key to it from anywhere: asked
        // for under the other municipality, it does not exist.
        $this->getJson("/api/v1/wards/{$own['path']}/1/issues/{$other['issue_public_id']}")
            ->assertNotFound();
    });
});

it('answers a tracking code from its own municipality only', function (): void {
    acrossTwoMunicipalities(function (array $own, array $other): void {
        /*
         * The proof the classification loop cannot give: this URL names no
         * municipality, so it is not built from $own and the loop never asks
         * it. Both municipalities are live here, each holding an approved
         * report, and the question is whether a code reaches its own and only
         * its own.
         */
        $body = json_encode(
            $this->getJson("/api/v1/issues/{$own['issue_public_id']}")->assertOk()->json(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        // It reached the right municipality: its own path, its own ward, its
        // own report's text.
        expect($body)->toContain($own['path'])
            ->and($body)->toContain(ucfirst($own['label']).'drain')
            // …and carries nothing of the other, not its path and not a word
            // of the report it holds.
            ->and($body)->not->toContain($other['path'])
            ->and($body)->not->toContain(ucfirst($other['label']).'drain')
            ->and($body)->not->toContain($other['issue_public_id']);
    });
});

it('ends the tenant after every request, so the next one starts clean', function (): void {
    acrossTwoMunicipalities(function (array $own): void {
        $this->getJson("/api/v1/wards/{$own['path']}/1")->assertOk();

        expect(app(TenantManager::class)->initialized())->toBeFalse();
    });
});

// -- central endpoints ---------------------------------------------------------------

it('serves the central endpoints without opening any tenant', function (): void {
    acrossTwoMunicipalities(function (array $own): void {
        $initialized = [];

        app('events')->listen(TenancyInitialized::class, function ($event) use (&$initialized): void {
            $initialized[] = $event->tenant->getKey();
        });

        foreach (['/api/v1/health', '/api/v1/local-levels', '/api/v1/published-paths', '/api/v1/search?q='.urlencode($own['path'])] as $url) {
            $this->getJson($url)->assertOk();
        }

        expect($initialized)->toBe([]);
    });
});

// -- jobs -------------------------------------------------------------------------------

it('runs each queued job in the municipality it was dispatched from', function (): void {
    config(['queue.default' => 'database']);

    acrossTwoMunicipalities(function (array $own, array $other, Tenant $ownTenant, Tenant $otherTenant): void {
        $tenancy = app(TenantManager::class);

        // Dispatched from inside each tenant; statement bodies, because a
        // PendingDispatch dispatches when it is destroyed.
        $tenancy->run($ownTenant, function () use ($own): void {
            WriteTenantProbeJob::dispatch($own['label']);
        });
        $tenancy->run($otherTenant, function () use ($other): void {
            WriteTenantProbeJob::dispatch($other['label']);
        });

        // The worker is left inside the OTHER tenant before it picks up the
        // first job: what it handles must follow the job, not the worker.
        $tenancy->initialize($otherTenant);

        // Drain everything: the imports that built the fixture queued their
        // own outbox jobs, and those must keep to their tenants as well. The
        // worker shares the test process, whose memory late in a full run is
        // past the default 128 MB, where a worker stops with exit code 12.
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--queue' => 'default', '--memory' => 1024])
            ->assertSuccessful()
            ->run();

        $tenancy->end();

        $probe = fn (): mixed => json_decode(
            (string) DB::connection('tenant')->table('settings')->where('key', 'probe')->value('value'),
            true,
        );

        expect(inTenant($ownTenant, $probe))->toBe(['message' => $own['label']])
            ->and(inTenant($otherTenant, $probe))->toBe(['message' => $other['label']]);
    });
});

// -- the importer -----------------------------------------------------------------------

it('keeps each import inside the municipality it named', function (): void {
    acrossTwoMunicipalities(function (array $own, array $other, Tenant $ownTenant): void {
        inTenant($ownTenant, function () use ($own, $other): void {
            expect(OfficeHolding::query()->pluck('person_id')->all())->toBe([$own['ids']['person']])
                ->and(TenantSource::query()->pluck('id')->all())->toBe([$own['ids']['local_source']])
                ->and(TenantAuditEvent::query()->whereIn('subject_id', array_values($other['ids']))->exists())->toBeFalse();
        });
    });
});

// -- schema guard (HW-E29-F03-T01) -----------------------------------------------------

it('puts only the municipality whose schema is behind into maintenance', function (): void {
    acrossTwoMunicipalities(function (array $own, array $other, Tenant $ownTenant, Tenant $otherTenant): void {
        // What a deploy leaves behind when hw:tenant:migrate stops at an
        // earlier municipality's failure: still active, on the old schema.
        $current = $ownTenant->schema_version;
        $ownTenant->forceFill(['schema_version' => '2026_01_01_000000_an_older_schema'])->save();

        $this->getJson("/api/v1/wards/{$own['path']}/1")->assertStatus(503);
        $this->getJson("/api/v1/wards/{$other['path']}/1")->assertOk();

        $ownTenant->forceFill(['schema_version' => $current])->save();
    });
});
