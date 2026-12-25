<?php

declare(strict_types=1);

use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Moderation\Actions\DetectReportVelocity;
use App\Modules\Moderation\Enums\VelocityAlertState;
use App\Modules\Moderation\Models\ReportVelocityAlert;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\GrantTenantRole;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| The per-ward report velocity alert (HW-E14-F05-T01; FR-MOD-06, docs/12 §16).
|
| docs/12 §16 answers mass political brigading with "per-ward report velocity
| alert to moderators" and nothing watched it, which was the v0.2 security
| review's one finding leaving a documented control unbuilt (`15` `F-05`).
|
| The reports here are written straight into the table rather than sent
| through the endpoint. Brigading is defined by WHEN reports arrived, and the
| endpoint will not take 200 reports backdated a fortnight — nor should it.
| The submission path has its own suite.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * Reports in one ward at a given time, from `$senders` different senders.
 *
 * Written with the connection's query builder: the point of each row is its
 * `submitted_at` and its sender, and going through the model would invite the
 * defaults the application sets for a live submission.
 */
function reportsAt(string $wardId, string $at, int $count, int $senders = 1): void
{
    /*
     * A category that this municipality's own replica actually has. The
     * central seeder does not fill the tenant copy, and which keys are in it
     * is the replica's business rather than this test's.
     */
    $category = (string) DB::connection(config('tenancy.tenant_connection'))
        ->table('issue_categories')
        ->value('key');

    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $rows[] = [
            'id' => (string) Str::uuid7(),
            // The real generator: the column has a format CHECK, and a
            // hand-rolled id here would be a second spelling of the format to
            // keep in step with the first.
            'public_id' => IssuePublicId::generate('beefcafe'),
            'ward_id' => $wardId,
            'category_key' => $category,
            'title' => 'A report',
            'description' => 'Something is wrong in this ward.',
            'language' => 'ne',
            'moderation_state' => 'pending',
            'lifecycle_status' => 'open',
            'location_public_precision' => 'ward_only',
            'reporter_relationship' => 'permanent_address',
            // Senders cycle, so `$senders` distinct ones send `$count`
            // reports between them.
            'client_fingerprint' => 'fingerprint-'.($i % $senders),
            'submitted_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ];
    }

    DB::connection(config('tenancy.tenant_connection'))->table('issues')->insert($rows);
}

/** The id of a ward by its number, inside an already-opened municipality. */
function wardNumbered(int $number): string
{
    return (string) TenantAdminUnit::query()->wards()->where('ward_number', $number)->value('id');
}

/** Staff of one municipality, able to read its queue. */
function alertStaff(Tenant $tenant, TenantRole $role = TenantRole::Moderator): StaffUser
{
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();

    app(DeclareAffiliation::class)->handle($staff, false);
    app(GrantTenantRole::class)->handle(operatorAdmin(), $staff, $tenant, $role);

    return $staff;
}

it('raises an alert when one ward runs far over its own recent average', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $ward = wardNumbered(1);

            // A fortnight of ordinary traffic: two reports a day.
            for ($day = 1; $day <= 14; $day++) {
                reportsAt($ward, now()->subDays($day)->toDateTimeString(), 2, 2);
            }

            // Then eleven reports from nine senders in the last six hours.
            reportsAt($ward, now()->subHours(2)->toDateTimeString(), 11, 9);

            $raised = app(DetectReportVelocity::class)->handle();

            expect($raised)->toHaveCount(1);

            $alert = ReportVelocityAlert::query()->firstOrFail();

            expect($alert->reports)->toBe(11)
                ->and($alert->distinct_reporters)->toBe(9)
                ->and($alert->state)->toBe(VelocityAlertState::Open)
                // The baseline is kept so a moderator can judge the alert
                // rather than trust a threshold they cannot see.
                ->and($alert->baseline_per_hour)->toBeGreaterThan(0.0)
                ->and($alert->multiple)->toBeGreaterThan(5.0);
        });
    });
});

it('says nothing about a ward whose rate has not moved', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $ward = wardNumbered(1);

            for ($day = 1; $day <= 14; $day++) {
                reportsAt($ward, now()->subDays($day)->toDateTimeString(), 8, 8);
            }

            // Two in the window, which is below this ward's own normal.
            reportsAt($ward, now()->subHours(1)->toDateTimeString(), 2, 2);

            expect(app(DetectReportVelocity::class)->handle())->toBe([])
                ->and(ReportVelocityAlert::query()->count())->toBe(0);
        });
    });
});

it('does not wake the rota for a quiet ward’s second report of the day', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $ward = wardNumbered(1);

            // A baseline of almost nothing: one report in a fortnight. Three
            // reports is a huge multiple of that and is still three reports.
            reportsAt($ward, now()->subDays(9)->toDateTimeString(), 1);
            reportsAt($ward, now()->subHours(1)->toDateTimeString(), 3, 3);

            expect(app(DetectReportVelocity::class)->handle())->toBe([]);
        });
    });
});

it('ignores a burst that is one person filing over and over', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $ward = wardNumbered(1);

            for ($day = 1; $day <= 14; $day++) {
                reportsAt($ward, now()->subDays($day)->toDateTimeString(), 2, 2);
            }

            /*
             * Twenty reports, one sender. That is the rate limiter's business
             * and it already has it (config/issues.php); calling it brigading
             * would teach the rota that the alert means "somebody is cross",
             * which is not what docs/12 §16 is about.
             */
            reportsAt($ward, now()->subHours(1)->toDateTimeString(), 20, 1);

            expect(app(DetectReportVelocity::class)->handle())->toBe([]);
        });
    });
});

it('measures each ward against itself, not against the municipality', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $busy = wardNumbered(1);
            $quiet = wardNumbered(2);

            // The busy ward takes 20 reports a day as a matter of course.
            for ($day = 1; $day <= 14; $day++) {
                reportsAt($busy, now()->subDays($day)->toDateTimeString(), 20, 20);
                reportsAt($quiet, now()->subDays($day)->toDateTimeString(), 2, 2);
            }

            // Both take eight in the window. For the busy ward that is a
            // quiet afternoon; for the quiet one it is four days' worth.
            reportsAt($busy, now()->subHours(1)->toDateTimeString(), 8, 8);
            reportsAt($quiet, now()->subHours(1)->toDateTimeString(), 8, 8);

            $raised = app(DetectReportVelocity::class)->handle();

            expect($raised)->toHaveCount(1)
                ->and((string) $raised[0]->ward_id)->toBe($quiet);
        });
    });
});

it('leaves the window it is judging out of the baseline it judges against', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $ward = wardNumbered(1);

            // Nothing at all before the window, and a run inside it. Counted
            // into its own average the run would dilute exactly the signal it
            // is compared against — and the busier the run the more it would
            // hide itself.
            reportsAt($ward, now()->subHours(1)->toDateTimeString(), 12, 12);

            $raised = app(DetectReportVelocity::class)->handle();

            expect($raised)->toHaveCount(1)
                ->and($raised[0]->baseline_per_hour)->toBe(0.0);
        });
    });
});

it('raises one alert for a campaign, not one an hour', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $ward = wardNumbered(1);

            reportsAt($ward, now()->subHours(1)->toDateTimeString(), 12, 12);

            $detect = app(DetectReportVelocity::class);

            expect($detect->handle())->toHaveCount(1)
                // The hourly schedule sees the same six-hour window five more
                // times. An unanswered alert suppresses the next outright.
                ->and($detect->handle())->toBe([])
                ->and($detect->handle())->toBe([])
                ->and(ReportVelocityAlert::query()->count())->toBe(1);
        });
    });
});

it('audits a raised alert as the system’s own act, with the numbers', function (): void {
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            reportsAt(wardNumbered(1), now()->subHours(1)->toDateTimeString(), 12, 12);

            app(DetectReportVelocity::class)->handle();

            /*
             * Read off the tenant connection by hand. The AuditEvent model is
             * bound to central (UsesCentralConnection) and this event was
             * written into the municipality's own table, where an event about
             * one municipality's reports belongs.
             */
            $event = DB::connection(config('tenancy.tenant_connection'))
                ->table('audit_events')
                ->where('action', DetectReportVelocity::AUDIT_RAISED)
                ->first();

            expect($event)->not->toBeNull();

            $changes = json_decode((string) $event->changes, true);

            expect($event->actor_type)->toBe('system')
                ->and($event->subject_type)->toBe('report_velocity_alert')
                ->and($changes['reports'] ?? null)->toBe(12)
                ->and($changes['distinct_reporters'] ?? null)->toBe(12);
        });
    });
});

it('hands open alerts to the queue screen without a second request', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        inTenant($tenant, function (): void {
            reportsAt(wardNumbered(2), now()->subHours(1)->toDateTimeString(), 12, 12);

            app(DetectReportVelocity::class)->handle();
        });

        $meta = asStaff(alertStaff($tenant), 'get', "/staff/tenants/{$tenant->tenant_key}/moderation/items")
            ->assertOk()
            ->json('meta');

        expect($meta['velocity_alerts'])->toHaveCount(1)
            ->and($meta['velocity_alerts'][0]['ward_number'])->toBe(2)
            ->and($meta['velocity_alerts'][0]['reports'])->toBe(12)
            ->and($meta['velocity_alerts'][0]['state'])->toBe('open');
    });
});

it('keeps showing an alert about one ward while a moderator filters to another', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        inTenant($tenant, function (): void {
            reportsAt(wardNumbered(2), now()->subHours(1)->toDateTimeString(), 12, 12);

            app(DetectReportVelocity::class)->handle();
        });

        // An alert about ward 2 is still true while somebody looks at ward 1.
        $meta = asStaff(alertStaff($tenant), 'get', "/staff/tenants/{$tenant->tenant_key}/moderation/items?ward=1")
            ->assertOk()
            ->json('meta');

        expect($meta['velocity_alerts'])->toHaveCount(1);
    });
});

it('lets anybody with a role answer an alert, and remembers who did', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $alertId = inTenant($tenant, function (): string {
            reportsAt(wardNumbered(1), now()->subHours(1)->toDateTimeString(), 12, 12);

            app(DetectReportVelocity::class)->handle();

            return (string) ReportVelocityAlert::query()->value('id');
        });

        // A verifier, not a moderator: nothing is published or refused by
        // answering an alert, and noticing is the thing it exists for.
        $staff = alertStaff($tenant, TenantRole::Verifier);

        $response = asStaff($staff, 'put', "/staff/tenants/{$tenant->tenant_key}/moderation/alerts/{$alertId}", [
            'state' => 'dismissed',
            'note' => 'Ward 2 football final; every one of these is a real blocked drain.',
        ])->assertOk();

        expect($response->json('data.state'))->toBe('dismissed');

        /*
         * Read inside the municipality rather than carried out of it: a
         * tenant model whose connection is gone throws the moment anything
         * touches it again, which is the point of UsesTenantConnection.
         */
        $answered = inTenant($tenant, function () use ($alertId): array {
            $alert = ReportVelocityAlert::query()->findOrFail($alertId);

            return [
                'state' => $alert->state,
                'answered_by' => (string) $alert->answered_by,
                'answered_at' => $alert->answered_at?->toIso8601String(),
                'note' => (string) $alert->note,
            ];
        });

        expect($answered['state'])->toBe(VelocityAlertState::Dismissed)
            ->and($answered['answered_by'])->toBe((string) $staff->id)
            ->and($answered['answered_at'])->not->toBeNull()
            ->and($answered['note'])->toContain('football final');
    });
});

it('answers 404 to staff of another municipality reaching for an alert', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $alertId = inTenant($tenant, function (): string {
            reportsAt(wardNumbered(1), now()->subHours(1)->toDateTimeString(), 12, 12);

            app(DetectReportVelocity::class)->handle();

            return (string) ReportVelocityAlert::query()->value('id');
        });

        $outsider = StaffUser::factory()->twoFactorConfirmed()->create();
        app(DeclareAffiliation::class)->handle($outsider, false);

        asStaff($outsider, 'put', "/staff/tenants/{$tenant->tenant_key}/moderation/alerts/{$alertId}", [
            'state' => 'dismissed',
        ])->assertNotFound();
    });
});

it('refuses an answer that is not one of the two', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $alertId = inTenant($tenant, function (): string {
            reportsAt(wardNumbered(1), now()->subHours(1)->toDateTimeString(), 12, 12);

            app(DetectReportVelocity::class)->handle();

            return (string) ReportVelocityAlert::query()->value('id');
        });

        // Reopening is not an answer, and "approved" is a verdict on content
        // rather than on a warning about it.
        foreach (['open', 'approved'] as $bad) {
            asStaff(alertStaff($tenant), 'put', "/staff/tenants/{$tenant->tenant_key}/moderation/alerts/{$alertId}", [
                'state' => $bad,
            ])->assertStatus(422);
        }
    });
});

it('refuses half an answer at the database, whatever the application does', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $ward = TenantAdminUnit::query()->wards()->value('id');

            expectRejectedByDatabase(fn () => DB::connection(config('tenancy.tenant_connection'))
                ->table('report_velocity_alerts')
                ->insert([
                    'id' => (string) Str::uuid7(),
                    'ward_id' => $ward,
                    'window_started_at' => now()->subHours(6),
                    'window_ended_at' => now(),
                    'reports' => 10,
                    'distinct_reporters' => 8,
                    'baseline_per_hour' => 0.5,
                    'multiple' => 3.3,
                    // Answered, with nobody having answered it.
                    'state' => 'acknowledged',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
        });
    }, tenantWithPublishedWards());
});
