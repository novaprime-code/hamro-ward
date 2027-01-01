<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\AccountDeletionController;
use App\Modules\Accounts\Http\Controllers\AccountExportController;
use App\Modules\Accounts\Http\Controllers\MeController;
use App\Modules\Accounts\Http\Controllers\MyIssuesController;
use App\Modules\Accounts\Http\Controllers\UserWardsController;
use App\Modules\Audit\Http\Controllers\TenantAuditController;
use App\Modules\Corrections\Http\Controllers\CorrectionNoteController;
use App\Modules\Corrections\Http\Controllers\CorrectionSubmissionController;
use App\Modules\Geography\Http\Controllers\LocalLevelController;
use App\Modules\Geography\Http\Controllers\SearchController;
use App\Modules\Issues\Http\Controllers\IssueByCodeController;
use App\Modules\Issues\Http\Controllers\IssueFormController;
use App\Modules\Issues\Http\Controllers\IssueSubmissionController;
use App\Modules\Issues\Http\Controllers\ReaderActionController;
use App\Modules\Issues\Http\Controllers\StaffIssueLifecycleController;
use App\Modules\Issues\Http\Controllers\WardIssuesController;
use App\Modules\Media\Http\Controllers\PhotographController;
use App\Modules\Media\Http\Controllers\UploadController;
use App\Modules\Moderation\Http\Controllers\ModerationAssignmentController;
use App\Modules\Moderation\Http\Controllers\ModerationDecisionController;
use App\Modules\Moderation\Http\Controllers\ModerationQueueController;
use App\Modules\Moderation\Http\Controllers\VelocityAlertController;
use App\Modules\Offices\Http\Controllers\PersonController;
use App\Modules\Offices\Http\Controllers\WardController;
use App\Modules\Provenance\Http\Controllers\EvidenceController;
use App\Modules\Publishing\Http\Controllers\PublishedPathsController;
use App\Modules\Staff\Http\Controllers\AffiliationController;
use App\Modules\Staff\Http\Controllers\RecusalController;
use App\Modules\Staff\Http\Controllers\SettingsController;
use App\Modules\Staff\Http\Controllers\StaffMeController;
use App\Modules\Staff\Http\Middleware\ResolveStaffTenant;
use App\Modules\Support\Http\Controllers\HealthController;
use App\Modules\Tenancy\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Prefix "api/v1" is applied in bootstrap/app.php.
| Routes are grouped per module as modules arrive (docs/06 §16).
|
| Everything here is read-only and unauthenticated: this is information a
| citizen may see without signing in, which is most of the platform (§9).
|
| The URL carries its own address — province/district/local-level/ward — and
| ResolveTenant turns the local-level segment into a database connection
| before any handler runs. Routes outside that group never touch a tenant.
|
| Every route is throttled. The limit is generous for the web tier and tight
| for anything else, because the web tier's requests each stand for many
| visitors while nothing else is supposed to be calling this at all — see
| SecurityServiceProvider and config/security.php. The per-visitor ceiling is
| not here and cannot be: visitors are behind the web tier, and Laravel sees
| them all as one address.
*/

// ---- Support ---------------------------------------------------------------

/*
 * Not throttled, deliberately. This is what a container health check and an
 * uptime monitor call, on a schedule, and a monitor that gets a 429 reports an
 * outage that is not happening. It touches no database and returns a fixed
 * shape, so there is nothing here to exhaust.
 */
Route::get('/health', HealthController::class)->name('api.v1.health');

Route::middleware('throttle:public-read')->group(function (): void {
    // ---- Geography: central only, the list a visitor picks from ------------

    Route::get('/local-levels', [LocalLevelController::class, 'index'])
        ->name('api.v1.local-levels.index');

    /*
     * Search and the sitemap feed both answer questions that span every
     * municipality, so neither can sit inside the tenant group: a visitor
     * searching has not chosen a municipality yet, and a sitemap is the list of
     * all of them.
     */
    Route::get('/search', SearchController::class)->name('api.v1.search');

    Route::get('/published-paths', PublishedPathsController::class)
        ->name('api.v1.published-paths');

    /*
     * One report by its tracking code alone (HW-E11-F02-T03), which is the
     * address on the receipt and the one a citizen reads out at a ward office.
     * Outside the tenant group on purpose: the code's first four characters
     * name the municipality, so this route resolves its own rather than
     * taking one from the path. See IssueByCodeController.
     *
     * The pattern is wide enough for a code as a person typed it — a missing
     * or extra dash, either case, the look-alikes Crockford allows — and the
     * controller does the real check. A space is not in it: in a URL a space
     * is %20, which means the link was built wrong, not that somebody typed
     * the code with a gap in it.
     */
    Route::get('/issues/{public_id}', IssueByCodeController::class)
        ->where('public_id', '[0-9A-Za-z-]{14,20}')
        ->name('api.v1.issues.show');

    // ---- Per-municipality: everything below resolves a tenant first --------

    Route::middleware(ResolveTenant::class)->group(function (): void {
        Route::get('/local-levels/{province}/{district}/{local_level}', [LocalLevelController::class, 'show'])
            ->name('api.v1.local-levels.show');

        Route::get('/wards/{province}/{district}/{local_level}/{ward}', [WardController::class, 'show'])
            ->whereNumber('ward')
            ->name('api.v1.wards.show');

        /*
         * What the report form needs before it draws anything: whether
         * reporting is paused here, which categories this municipality
         * accepts, and the lengths its counters must respect
         * (HW-E11-F02-T01). Declared before the tracking-code route for
         * readability; the two cannot collide, because `new` is shorter than
         * any code that route's pattern accepts.
         */
        Route::get('/wards/{province}/{district}/{local_level}/{ward}/issues/new', IssueFormController::class)
            ->whereNumber('ward')
            ->name('api.v1.wards.issues.form');

        /*
         * The approved reports about a ward (HW-E11-F01-T03). Under the
         * ward's own address, because a report is about a ward and the ward
         * is what selects the municipality's database.
         *
         * The detail route takes the tracking code rather than a uuid: it is
         * what the receipt gave the citizen, what a person can read out, and
         * it already names its municipality (docs/12 §6). The pattern here
         * only keeps nonsense out of the handler — the code is normalised and
         * checked properly in the controller, so a lowercase or mistyped one
         * still resolves.
         */
        Route::get('/wards/{province}/{district}/{local_level}/{ward}/issues', [WardIssuesController::class, 'index'])
            ->whereNumber('ward')
            ->name('api.v1.wards.issues.index');

        Route::get('/wards/{province}/{district}/{local_level}/{ward}/issues/{public_id}', [WardIssuesController::class, 'show'])
            ->whereNumber('ward')
            ->where('public_id', '[0-9A-Za-z-]{14,20}')
            ->name('api.v1.wards.issues.show');

        // The person behind a seat row (HW-E05-F02).
        Route::get('/persons/{province}/{district}/{local_level}/{person}', [PersonController::class, 'show'])
            ->name('api.v1.persons.show');

        /*
         * Show the working (HW-E04-F02). subject_type is constrained here as
         * well as allowlisted in the query: two independent statements of the
         * same rule, so that a future subject added to one and forgotten in the
         * other fails closed rather than open.
         *
         * subject_id is constrained to a uuid so that anything else is a 404
         * from the router, before a query runs.
         */
        Route::get(
            '/evidence/{province}/{district}/{local_level}/{subject_type}/{subject_id}',
            [EvidenceController::class, 'show'],
        )
            ->whereIn('subject_type', ['office_holding', 'vacancy', 'ward_office', 'admin_unit', 'person', 'party'])
            ->whereUuid('subject_id')
            ->name('api.v1.evidence.show');
    });
});

// ---- Signed in ---------------------------------------------------------------

/*
 * Cookie sessions through Sanctum's SPA mode (docs/12 §11.2). Signing in and
 * out is Fortify's, at /login, /two-factor-challenge and /user/* — reached
 * same-origin through the web tier. `auth.host` authenticates against the
 * guard the host selected, and for staff also requires confirmed two-factor
 * and a session inside its limits.
 */
Route::middleware(['auth:sanctum', 'auth.host'])->group(function (): void {
    Route::get('/me', MeController::class)->name('api.v1.me');

    /*
     * Leaving, and taking the data with you (HW-E30-F03-T03, docs/12 §15).
     *
     * The export comes first in the screens and so does it here: deletion is
     * offered without argument precisely because a citizen can keep a copy of
     * their reports. Neither route opens a municipality — the export reads
     * central's index of the citizen's own reports, and the deletion hands
     * the municipalities to a background drain, because §4.4 forbids a
     * request handler from walking the tenant databases and a deletion must
     * not fail because one of them is down.
     *
     * DELETE asks for the password again. A session cookie on a borrowed
     * phone is enough to read the account; it must not be enough to end it.
     */
    Route::get('/me/export', AccountExportController::class)->name('api.v1.me.export');
    Route::delete('/me', AccountDeletionController::class)->name('api.v1.me.destroy');

    /*
     * Saved wards (HW-E30-F02-T01, docs/12 §12). A ward is addressed by its
     * slug path and number, which is what the picker and the URL already
     * carry; the saved row itself is addressed by its own id, because an
     * account can save one ward twice under two relationships.
     *
     * Not gated on a verified address: saving where you live is how an
     * account becomes useful, and it grants nothing on its own. Reporting is
     * the thing verification gates (User::canReport).
     */
    Route::get('/me/wards', [UserWardsController::class, 'index'])->name('api.v1.me.wards.index');
    Route::post('/me/wards', [UserWardsController::class, 'store'])->name('api.v1.me.wards.store');
    Route::delete('/me/wards/{saved_ward}', [UserWardsController::class, 'destroy'])
        ->whereUuid('saved_ward')
        ->name('api.v1.me.wards.destroy');
    Route::put('/me/wards/{saved_ward}/primary', [UserWardsController::class, 'makePrimary'])
        ->whereUuid('saved_ward')
        ->name('api.v1.me.wards.primary');

    /*
     * My reports (HW-E30-F03-T01, docs/12 §14). The list opens no
     * municipality — it reads central's index — and the detail opens exactly
     * the one the tracking code names, so neither needs ResolveTenant.
     *
     * The same code pattern as the public read, for the same reason: a code
     * is typed by hand, so the route has to accept the forms a person
     * produces and let the controller normalise them.
     */
    Route::get('/me/issues', [MyIssuesController::class, 'index'])->name('api.v1.me.issues.index');
    Route::get('/me/issues/{public_id}', [MyIssuesController::class, 'show'])
        ->where('public_id', '[0-9A-Za-z-]{14,20}')
        ->name('api.v1.me.issues.show');

    // Saying a refusal was a mistake (HW-E15-F02-T03). Once per report, so
    // the report limits are its limit.
    Route::post('/me/issues/{public_id}/appeal', [MyIssuesController::class, 'appeal'])
        ->where('public_id', '[0-9A-Za-z-]{14,20}')
        ->name('api.v1.me.issues.appeal');

    /*
     * The reporter's own photographs, before anyone else may see them
     * (HW-E12-F01-T03). Under the report's own address, because that is what
     * the ownership check is against: a code of one's own cannot be used to
     * reach a photograph attached to somebody else's report.
     */
    Route::get('/me/issues/{public_id}/photos/{media}/{variant}', [PhotographController::class, 'mine'])
        ->where('public_id', '[0-9A-Za-z-]{14,20}')
        ->whereUuid('media')
        ->where('variant', '[a-z]{2,8}')
        ->name('api.v1.me.issues.photo');

    /*
     * Reporting a problem (HW-E11-F01-T02, FR-ISS-01). The only write in this
     * API that opens a tenant, so it is the only route that needs both the
     * session and ResolveTenant — which is why it sits here rather than with
     * the public reads above: the groups differ by authentication, not by
     * whether a municipality is involved.
     *
     * Verification is NOT checked by middleware. A `verified` middleware
     * answers 403 with Laravel's own body, and the report flow needs to tell
     * these refusals apart (paused, unverified, over the limit) by problem
     * type — so the check is in SubmitIssue with the others.
     */
    Route::middleware(ResolveTenant::class)->post(
        '/wards/{province}/{district}/{local_level}/{ward}/issues',
        IssueSubmissionController::class,
    )
        ->whereNumber('ward')
        ->name('api.v1.wards.issues.store');
});

/*
 * Photographs for a report (HW-E12-F01-T01, docs/06 §7).
 *
 * Inside ResolveTenant, like every other route that touches a municipality's
 * data: the photograph belongs to one municipality from the moment it exists,
 * and the URL saying so is what puts its object key under that tenant's
 * prefix. Throttled hard — this is the only endpoint on the platform that
 * writes a file.
 */
Route::middleware(['auth:sanctum', 'auth.host', 'throttle:uploads', ResolveTenant::class])->group(function (): void {
    Route::post('/uploads/{province}/{district}/{local_level}', UploadController::class)
        ->name('api.v1.uploads.store');
});

/*
 * "There is a mistake on this page" (HW-E15-F01-T01, FR-COR-02).
 *
 * The only write on this platform with no `auth:sanctum` in front of it, and
 * that is the feature rather than an oversight: a correction needs no account
 * (docs/05 §8.3), because the reader who notices a wrong phone number is
 * usually the one who tried to ring it, and asking them to register first is
 * how the correction does not arrive. Turnstile and the limits in
 * SubmitCorrection carry the weight an account would have carried, and no
 * correction reaches a reader without a moderator acting on it.
 *
 * Inside ResolveTenant like every other route that touches a municipality's
 * data: the correction is written into the municipality named in the URL, so
 * it cannot be about one and stored in another.
 *
 * Its own named limiter, keyed by address: the uploads one keys by account,
 * which is the empty string for everybody who is not signed in.
 */
Route::middleware(['throttle:corrections', ResolveTenant::class])->group(function (): void {
    Route::post('/corrections/{province}/{district}/{local_level}', CorrectionSubmissionController::class)
        ->name('api.v1.corrections.store');
});

/*
 * What a reader may do about a published report without an account
 * (HW-E11-F03-T02, HW-E11-F04; FR-ISS-13, FR-ISS-14). The tracking code names
 * the municipality, as it does for the report's own page.
 */
Route::middleware('throttle:reader-actions')->group(function (): void {
    Route::post('/issues/{public_id}/flags', [ReaderActionController::class, 'flag'])
        ->where('public_id', '[0-9A-Za-z-]{14,20}')
        ->name('api.v1.issues.flags.store');
    Route::post('/issues/{public_id}/confirmations', [ReaderActionController::class, 'confirm'])
        ->where('public_id', '[0-9A-Za-z-]{14,20}')
        ->name('api.v1.issues.confirmations.store');
});

// Admin host only: EnsureAdminHost (global) answers 404 anywhere else.
Route::middleware(['auth:sanctum', 'auth.host'])->prefix('staff')->group(function (): void {
    Route::get('/me', StaffMeController::class)->name('api.v1.staff.me');

    /*
     * The submission kill switch and the settings beside it
     * (HW-E11-F01-T04, docs/12 §12.4). operator_admin only, checked in the
     * controller rather than by a middleware, because the platform half has
     * no tenant for StaffTenantPolicy to authorize against.
     *
     * Neither route opens a tenant through ResolveTenant: the municipality is
     * named by its tenant key, not by a public slug path, so that pausing a
     * municipality does not depend on it being published and reachable.
     * ChangeSetting opens the tenant itself to write the row.
     */
    Route::get('/settings', [SettingsController::class, 'indexPlatform'])
        ->name('api.v1.staff.settings.index');

    Route::put('/settings/{key}', [SettingsController::class, 'platform'])
        ->name('api.v1.staff.settings.platform');

    Route::get('/tenants/{tenant_key}/settings', [SettingsController::class, 'indexTenant'])
        ->where('tenant_key', '[0-9a-f]{8}')
        ->name('api.v1.staff.settings.tenant.index');

    Route::put('/tenants/{tenant_key}/settings/{key}', [SettingsController::class, 'tenant'])
        ->where('tenant_key', '[0-9a-f]{8}')
        ->name('api.v1.staff.settings.tenant');

    /*
     * Affiliation declarations and recusals (HW-E13-F01-T04, D-002,
     * docs/01 §8.2). Central: an affiliation is a fact about a person, not
     * about a municipality, and the D-002 checks have to hold in all of them
     * at once — so none of these routes goes near ResolveTenant.
     *
     * The split between `/me/...` and the operator admin's routes is the
     * access rule, written into the URL rather than hidden in a condition:
     * the `me` routes can only ever reach the caller's own row, so there is
     * no id to get wrong and no way to ask for somebody else's.
     */
    Route::get('/me/affiliation', [AffiliationController::class, 'show'])
        ->name('api.v1.staff.affiliation.show');
    Route::put('/me/affiliation', [AffiliationController::class, 'update'])
        ->name('api.v1.staff.affiliation.update');

    Route::get('/me/recusals', [RecusalController::class, 'mine'])
        ->name('api.v1.staff.recusals.mine');
    Route::post('/me/recusals', [RecusalController::class, 'recuseMyself'])
        ->name('api.v1.staff.recusals.mine.store');

    Route::get('/affiliations', [AffiliationController::class, 'index'])
        ->name('api.v1.staff.affiliations.index');
    Route::post('/affiliations/{staff_user}/review', [AffiliationController::class, 'review'])
        ->whereUuid('staff_user')
        ->name('api.v1.staff.affiliations.review');

    Route::get('/staff-users/{staff_user}/recusals', [RecusalController::class, 'index'])
        ->whereUuid('staff_user')
        ->name('api.v1.staff.recusals.index');
    Route::post('/staff-users/{staff_user}/recusals', [RecusalController::class, 'store'])
        ->whereUuid('staff_user')
        ->name('api.v1.staff.recusals.store');
    Route::delete('/recusals/{recusal}', [RecusalController::class, 'destroy'])
        ->whereUuid('recusal')
        ->name('api.v1.staff.recusals.destroy');

    /*
     * One municipality's queue, its decisions and its trail
     * (HW-E14-F01-T03, FR-MOD-01..06, FR-AUD-03).
     *
     * ResolveStaffTenant does three things no controller should be trusted to
     * remember: it finds the municipality by its tenant key, it refuses a
     * member of staff who has no live membership there — 404, so that one
     * municipality's staff cannot map another's — and it points the tenant
     * connections at that database for the rest of the request.
     *
     * The key, not a slug path: staff work on a municipality before it is
     * published, and an address that depended on publication would hide
     * exactly the municipalities that still need work.
     */
    Route::middleware(ResolveStaffTenant::class)
        ->prefix('tenants/{tenant_key}')
        ->where(['tenant_key' => '[0-9a-f]{8}'])
        ->group(function (): void {
            Route::get('/moderation/items', [ModerationQueueController::class, 'index'])
                ->name('api.v1.staff.moderation.items.index');

            Route::get('/moderation/items/{item}', [ModerationQueueController::class, 'show'])
                ->whereUuid('item')
                ->name('api.v1.staff.moderation.items.show');

            Route::post('/moderation/items/{item}/decisions', [ModerationDecisionController::class, 'store'])
                ->whereUuid('item')
                ->name('api.v1.staff.moderation.decisions.store');

            // The public "corrected on" line for an accepted correction
            // (FR-COR-03). One per correction, so PUT writes or replaces it.
            Route::put('/moderation/items/{item}/note', [CorrectionNoteController::class, 'update'])
                ->whereUuid('item')
                ->name('api.v1.staff.moderation.note.update');

            Route::delete('/moderation/items/{item}/note', [CorrectionNoteController::class, 'destroy'])
                ->whereUuid('item')
                ->name('api.v1.staff.moderation.note.destroy');

            /*
             * Taking an item and putting it back are two verbs on one noun,
             * which is what PUT and DELETE on the same address are for. There
             * is no endpoint for assigning work to somebody else; see the
             * controller for why.
             */
            /*
             * Answering a brigading alert (HW-E14-F05-T01; docs/12 §16).
             * Open to every role that may read the queue, for the queue's own
             * reason: nothing is published or refused by answering one, and a
             * verifier saying "yes, I have seen this" is the thing the alert
             * exists for. Reading them needs no route — the open ones ride
             * along in the queue's meta.
             */
            Route::put('/moderation/alerts/{alert}', [VelocityAlertController::class, 'update'])
                ->name('api.v1.staff.moderation.alerts.update');

            Route::put('/moderation/items/{item}/assignment', [ModerationAssignmentController::class, 'take'])
                ->whereUuid('item')
                ->name('api.v1.staff.moderation.assignment.take');

            Route::delete('/moderation/items/{item}/assignment', [ModerationAssignmentController::class, 'release'])
                ->whereUuid('item')
                ->name('api.v1.staff.moderation.assignment.release');

            // The report's own timeline, by the code on the citizen's receipt.
            Route::post('/issues/{public_id}/status', StaffIssueLifecycleController::class)
                ->where('public_id', '[0-9A-Za-z-]{14,20}')
                ->name('api.v1.staff.issues.status');

            /*
             * A pending report's photographs, for the moderator deciding it
             * (HW-E12-F01-T03). Streamed rather than linked: see
             * PhotographController for why a signed URL is the wrong tool
             * for something that must stop being readable on rejection.
             */
            Route::get('/media/{media}/{variant}', [PhotographController::class, 'staff'])
                ->whereUuid('media')
                ->where('variant', '[a-z]{2,8}')
                ->name('api.v1.staff.media.show');

            Route::get('/audit', TenantAuditController::class)
                ->name('api.v1.staff.audit.index');
        });
});
