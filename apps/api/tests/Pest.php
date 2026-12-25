<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\IndexUserIssue;
use App\Modules\Accounts\Models\User;
use App\Modules\Geography\Actions\PublishAdminUnit;
use App\Modules\Geography\Actions\RefreshSlugPaths;
use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Enums\LocalLevelType;
use App\Modules\Geography\Models\AdminUnit;
use App\Modules\Geography\Models\AdminUnitSlug;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Imports\Support\ImportFile;
use App\Modules\Issues\Enums\IssueLanguage;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Publishing\Actions\IndexPersonPage;
use App\Modules\Publishing\Jobs\DispatchTenantOutbox;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\CreateTenantDatabase;
use App\Modules\Tenancy\Actions\DropTenantDatabase;
use App\Modules\Tenancy\Actions\MigrateTenant;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use App\Modules\Tenancy\Actions\SyncTenantReferenceData;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Pest\Support\HigherOrderTapProxy;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/*
| Feature and Unit tests boot the Laravel application.
| Arch tests run without it (tests/Arch).
*/
uses(TestCase::class)->in('Feature', 'Unit');

/**
 * The running test case, for helper functions that live outside a test
 * closure and so have no $this. Pest's test() with no arguments wraps it in a
 * proxy and is declared to return a pending call as well, so analysis cannot
 * see getJson() or artisan() through it; this unwraps it and says so.
 */
function testCase(): TestCase
{
    $proxy = test();

    if (! $proxy instanceof HigherOrderTapProxy || ! $proxy->target instanceof TestCase) {
        throw new LogicException('testCase() is only available while a Feature or Unit test is running.');
    }

    return $proxy->target;
}

/**
 * Runs a statement the database must reject. The savepoint keeps the test's
 * outer transaction usable afterwards (PostgreSQL aborts it otherwise).
 */
/** @param  Closure(): mixed  $statement */
function expectRejectedByDatabase(Closure $statement): void
{
    expect(fn () => DB::connection('central')->transaction($statement))
        ->toThrow(QueryException::class);
}

/**
 * The same, inside the currently initialized tenant. A tenant database has its
 * own constraints — the seat exclusion, the seat-reference trigger — and they
 * need proving separately from the central ones.
 *
 * @param  Closure(): mixed  $statement
 */
function expectRejectedByTenantDatabase(Closure $statement): void
{
    expect(fn () => DB::connection((string) config('tenancy.tenant_connection'))->transaction($statement))
        ->toThrow(QueryException::class);
}

/**
 * The initialized tenant's first ward and its local level — the two
 * constituencies every ward page shows side by side (docs/02 §4.1).
 *
 * @return array{0: string, 1: string} ward id, local level id
 */
function tenantSeatContext(): array
{
    $localLevel = TenantAdminUnit::query()
        ->where('level', AdminLevel::LocalLevel->value)
        ->firstOrFail();

    $ward = TenantAdminUnit::query()
        ->where('level', AdminLevel::Ward->value)
        ->orderBy('ward_number')
        ->firstOrFail();

    return [$ward->id, $localLevel->id];
}

/**
 * A tenant on a published local level with published wards — the state a real
 * municipality is in once it goes live, and the only state in which
 * v_current_seats generates anything.
 *
 * Returns the tenant; its local level and wards are on the central connection.
 */
function tenantWithPublishedWards(
    int $wards = 2,
    LocalLevelType $type = LocalLevelType::SubMetropolitanCity,
    int $unpublishedWards = 0,
): Tenant {
    $localLevel = AdminUnit::factory()->localLevel($type)->published()->create();

    // range(1, 0) counts backwards in PHP, so count with for instead.
    for ($number = 1; $number <= $wards; $number++) {
        AdminUnit::factory()->ward($number)->childOf($localLevel)->published()->create();
    }

    for ($offset = 1; $offset <= $unpublishedWards; $offset++) {
        AdminUnit::factory()->ward($wards + $offset)->childOf($localLevel)->create();
    }

    /*
     * Real onboarding cannot reach a unit that has no slug path — the command
     * resolves the local level BY its path, and RefreshSlugPaths walks the
     * whole current subtree, so the wards always have one too. Building the
     * fixture without this left admin_unit_slugs empty, the sync had nothing
     * to copy, and a tenant came up with null slug_paths: no ward URLs at
     * all, in the fixture every seat test runs on.
     */
    app(RefreshSlugPaths::class)->handle($localLevel->refresh());

    return Tenant::factory()->forLocalLevel($localLevel)->create();
}

/**
 * A municipality part-way through onboarding: ward 1 is published, ward 2 is
 * still being checked. Nothing about ward 2 may reach a public page.
 */
function tenantWithOneUnpublishedWard(): Tenant
{
    return tenantWithPublishedWards(wards: 1, unpublishedWards: 1);
}

/**
 * Creates and migrates a throwaway tenant database, syncs its reference data,
 * runs the test, then drops the database.
 *
 * @param  Closure(Tenant): void  $test
 */
function withTenantDatabase(Closure $test, ?Tenant $tenant = null): void
{
    $tenant ??= Tenant::factory()->create();

    try {
        app(CreateTenantDatabase::class)->handle($tenant);
        app(MigrateTenant::class)->handle($tenant);
        app(SyncTenantReferenceData::class)->handle($tenant);

        $test($tenant->refresh());
    } finally {
        app(DropTenantDatabase::class)->handle($tenant);
    }
}

/*
| Import sheets (hw:import). Shared by the importer's own tests and by the
| tenant isolation suite, which builds its two municipalities through the
| importer so that real, verified evidence sits on both sides of the boundary.
|
| Sheets are written to a fresh temporary directory each, removed when the
| process ends.
*/

/**
 * Writes a sheet to a fresh directory. Rows are given by column name; the
 * header is always the exact one from docs/05 §13, in its order.
 *
 * @param  array<string, list<array<string, string>>>  $files
 */
function sheet(array $files): string
{
    $directory = sys_get_temp_dir().'/hw-import-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    register_shutdown_function(static fn () => removeSheet($directory));

    foreach ($files as $name => $rows) {
        $columns = ImportFile::from($name)->columns();
        $handle = fopen($directory.'/'.$name, 'w');
        fputcsv($handle, $columns, escape: '');

        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $column): string => $row[$column] ?? '', $columns), escape: '');
        }

        fclose($handle);
    }

    return $directory;
}

/**
 * Deletes a sheet directory at process exit. Plain PHP on purpose: shutdown
 * functions run after the application is torn down, when a facade has no
 * container left to resolve from — and a fatal error there fails the whole
 * run with exit code 255 after every test has passed.
 */
function removeSheet(string $directory): void
{
    foreach (glob($directory.'/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($directory);
}

/** @param  array<string, mixed>  $options */
function runImport(string $directory, array $options = []): int
{
    $report = $directory.'/report.md';

    return testCase()->artisan('hw:import', ['directory' => $directory, '--force' => true, '--report' => $report, ...$options])
        ->run();
}

function lastReport(string $directory): string
{
    return (string) file_get_contents($directory.'/report.md');
}

/** The tenant's local level as a slug path, e.g. pradesh-x/jilla-y/nagar-z. */
function tenantPath(Tenant $tenant): string
{
    return (string) AdminUnitSlug::query()
        ->where('admin_unit_id', $tenant->admin_unit_id)
        ->where('is_current', true)
        ->value('slug_path');
}

/**
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function inTenant(Tenant $tenant, Closure $callback): mixed
{
    return app(TenantManager::class)->run($tenant, $callback, allowInactive: true);
}

/**
 * Publishes the country, province and district above a tenant's municipality.
 * The factory publishes the municipality and its wards but not what sits above
 * them, and the public read path hides anything under an unpublished
 * ancestor — so without this, every request about the tenant is a 404.
 */
function publishAncestorsOf(Tenant $tenant): void
{
    foreach (AdminUnit::query()->findOrFail($tenant->admin_unit_id)->ancestors() as $ancestor) {
        if (! $ancestor->is_published) {
            app(PublishAdminUnit::class)->publish($ancestor);
        }
    }
}

/*
| Citizen reports (HW-E11). Shared by the submission suite, the public
| endpoints and the kill switch, which all need the same two things: a
| municipality that is actually live, and a valid report body.
*/

/**
 * A municipality in the state a real one is in once it has gone live: wards
 * published, ancestors published, its database migrated and its reference
 * data synced. `unpublishedWards` adds wards that exist but are still being
 * checked, which must behave as though they do not exist.
 *
 * @param  Closure(Tenant, string): void  $test  the tenant and its slug path
 */
function withLiveMunicipality(Closure $test, int $wards = 2, int $unpublishedWards = 0): void
{
    withTenantDatabase(function (Tenant $tenant) use ($test): void {
        publishAncestorsOf($tenant);

        $test($tenant, tenantPath($tenant));
    }, tenantWithPublishedWards(wards: $wards, unpublishedWards: $unpublishedWards));
}

/*
|--------------------------------------------------------------------------
| Photographs
|--------------------------------------------------------------------------
|
| Shared because two suites need them: the upload pipeline's own tests, and
| the tests of what happens to a photograph once a report carries it.
*/

/**
 * Where a municipality's uploads go, on the public host by name.
 *
 * Absolute, for the reason sendReport() spells out: a relative URL resolves
 * against the host of the LAST request, so after a staff call an upload
 * would quietly be posted to the admin host and answered with a 401 about
 * something else entirely.
 */
function uploadUrl(Tenant $tenant): string
{
    return rtrim((string) config('app.url'), '/').'/api/v1/uploads/'.tenantPath($tenant);
}

/** A real JPEG, carrying real GPS coordinates in its EXIF. */
function photoWithGps(string $name = 'pothole.jpg', int $width = 1200, int $height = 800): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'hw-photo').'.jpg';

    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 40, 80, 60));
    imagejpeg($image, $path, 90);
    imagedestroy($image);

    // Little-endian TIFF whose IFD0 points at a GPS IFD: a point in Kathmandu.
    $tiff = "II\x2A\x00\x08\x00\x00\x00".pack('v', 1).pack('vvVV', 0x8825, 4, 1, 26).pack('V', 0);
    $valuesAt = 26 + 2 + (4 * 12) + 4;
    $gps = pack('v', 4)
        .pack('vvVa4', 1, 2, 2, "N\x00\x00\x00")
        .pack('vvVV', 2, 5, 3, $valuesAt)
        .pack('vvVa4', 3, 2, 2, "E\x00\x00\x00")
        .pack('vvVV', 4, 5, 3, $valuesAt + 24)
        .pack('V', 0)
        .pack('VVVVVV', 27, 1, 42, 1, 25, 1)
        .pack('VVVVVV', 85, 1, 18, 1, 55, 1);

    $app1 = "Exif\x00\x00".$tiff.$gps;
    $jpeg = (string) file_get_contents($path);
    file_put_contents($path, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2));

    return new UploadedFile($path, $name, 'image/jpeg', null, true);
}

/**
 * A municipality with however many wards a test needs.
 *
 * @return list<AdminUnit>
 */
function wardsForAccount(int $count = 1): array
{
    $localLevel = AdminUnit::factory()->localLevel(LocalLevelType::Municipality)->published()->create();

    $wards = [];

    for ($number = 1; $number <= $count; $number++) {
        $wards[] = AdminUnit::factory()->ward($number)->childOf($localLevel)->published()->create();
    }

    return $wards;
}

/**
 * Files a report in a municipality the way SubmitIssue does — the row, its
 * first timeline step, and the outbox event — without going through the HTTP
 * endpoint, whose rate limits and Turnstile are IssueSubmissionTest's subject.
 *
 * @param  array<string, mixed>  $overrides
 */
function reportBy(Tenant $tenant, ?User $reporter, array $overrides = [], int $wardNumber = 1): Issue
{
    return inTenant($tenant, function () use ($tenant, $reporter, $overrides, $wardNumber): Issue {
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
            'reporter_user_id' => $reporter?->id,
            'reporter_relationship' => ReporterRelationship::PermanentAddress,
            'client_fingerprint' => hash('sha256', 'my-issues-test'),
            'moderation_state' => ModerationState::Pending,
        ]);

        if ($overrides !== []) {
            // setAttribute, not forceFill: the overrides are built by the
            // caller, and Larastan 3.16 types forceFill's argument as the
            // model's own properties.
            foreach ($overrides as $column => $value) {
                $issue->setAttribute($column, $value);
            }

            $issue->save();
        }

        IssueStatusEvent::query()->create([
            'issue_id' => $issue->id,
            'from_status' => null,
            'to_status' => LifecycleStatus::Open,
        ]);

        app(RecordOutboxEvent::class)->handle('issue.submitted', 'issue', $issue->id, [
            'ward_id' => $ward->id,
            'public_id' => $issue->public_id,
            'reporter_user_id' => $reporter?->id,
        ]);

        return $issue;
    });
}

/** Drains the municipality's outbox, as the scheduler does every minute. */
function drain(Tenant $tenant): void
{
    app(DispatchTenantOutbox::class, ['tenantId' => $tenant->id])->handle(
        app(TenantManager::class),
        app(IndexPersonPage::class),
        app(IndexUserIssue::class),
    );
}

/**
 * One valid report body (docs/05 §6.2 bounds, docs/09 §5.5 fields).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reportBody(array $overrides = []): array
{
    return [
        'category_key' => 'drainage',
        'title' => 'Blocked drain by the school',
        'description' => 'The drain has overflowed onto the road since Tuesday and children walk through it.',
        'language' => 'en',
        ...$overrides,
    ];
}

/**
 * A report sent the way the report flow sends it: as the signed-in citizen,
 * to the ward's own address. A null user is a signed-out visitor.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function sendReport(?User $user, string $path, int $ward, array $body = []): TestResponse
{
    /*
     * The guard is named rather than left to the default. actingAs() also
     * makes its guard the default one, so a test that signed a staff account
     * in first would otherwise put a citizen on the staff guard — and the
     * public host authenticates only `web` (ConfigureAuthForHost).
     */
    $request = $user === null ? testCase() : testCase()->actingAs($user, 'web');

    /*
     * The public host, named. A relative URL in a test is resolved against
     * the URL generator's current root, which is the host of the LAST
     * request — so after a staff call on the admin host, a citizen's report
     * would silently be sent there, where the guard is staff's and the
     * answer is a 404 about something else entirely.
     */
    $base = rtrim((string) config('app.url'), '/');

    return $request->postJson("{$base}/api/v1/wards/{$path}/{$ward}/issues", reportBody($body));
}

/**
 * A correction sent the way the corrections form sends it: to the
 * municipality whose page the reader was on. A null user is a signed-out
 * reader, which is the case this endpoint exists for.
 *
 * Absolute for the same reason sendReport is, and it matters more here: the
 * suites that decide a correction call the staff queue on the admin host
 * first, so a relative URL would post the correction there.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function sendCorrection(?User $user, string $path, array $body = []): TestResponse
{
    $request = $user === null ? testCase() : testCase()->actingAs($user, 'web');
    $base = rtrim((string) config('app.url'), '/');

    return $request->postJson("{$base}/api/v1/corrections/{$path}", [
        'page_url' => '/ne/about',
        'message' => 'The phone number for the ward office is out of date.',
        ...$body,
    ]);
}

/*
|--------------------------------------------------------------------------
| Staff sessions on the admin host
|--------------------------------------------------------------------------
|
| Reaching a staff endpoint in a test takes more than actingAs(): the admin
| host has to be configured, the request has to arrive on it, and the session
| has to carry the stamps AuthenticateForHost reads (docs/12 §11.2). These
| three helpers are that setup, shared because every staff suite needs it.
*/

/** Points config at the admin host. Call it in a beforeEach. */
function withAdminHost(): void
{
    config([
        'staff.admin_host' => 'admin.hamroward.test',
        'sanctum.stateful' => ['hamroward.test', 'admin.hamroward.test'],
    ]);
}

/** An operator admin, past enrolment, as a signed-in staff session needs. */
function operatorAdmin(): StaffUser
{
    return StaffUser::factory()->operatorAdmin()->twoFactorConfirmed()->create();
}

/** A member of staff with no global role: memberships are their only authority. */
function plainStaff(): StaffUser
{
    return StaffUser::factory()->twoFactorConfirmed()->create();
}

/**
 * One request on the admin host, with the stamps a real staff sign-in leaves.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function asStaff(StaffUser $staff, string $method, string $path, array $body = []): TestResponse
{
    return testCase()->actingAs($staff, 'staff')
        ->withHeaders(['Origin' => 'http://admin.hamroward.test'])
        ->withSession([
            'staff.signed_in_at' => now()->getTimestamp(),
            'staff.last_seen_at' => now()->getTimestamp(),
        ])
        ->json($method, 'http://admin.hamroward.test/api/v1'.$path, $body);
}
