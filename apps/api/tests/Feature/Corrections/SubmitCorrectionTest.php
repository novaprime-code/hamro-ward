<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Corrections\Models\Correction;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Moderation\Enums\ModerationQueue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/*
| "There is a mistake on this page" (HW-E15-F01-T01, FR-COR-02, docs/05 §8.3).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * Send a correction to a municipality, as a reader of one of its pages.
 *
 * Absolute, for the reason sendReport() spells out in Pest.php: a relative
 * URL resolves against the host of the LAST request, so a test that touched
 * the admin host first would quietly post this there.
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

it('takes a correction from somebody with no account at all', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        /*
         * The point of the whole feature. The reader most likely to notice
         * that a phone number is wrong is the one who tried to ring it, and
         * asking them to register first is how the correction never arrives.
         */
        $response = sendCorrection(null, $path);

        $response->assertCreated()
            ->assertJsonPath('data.state', 'pending')
            ->assertJsonStructure(['data' => ['public_id', 'state', 'submitted_at', 'review_hours']]);

        $code = $response->json('data.public_id');

        // The tracking code names its municipality, the way a report's does:
        // four characters of the tenant key, then ten Crockford base32.
        expect($code)->toStartWith(substr($tenant->tenant_key, 0, 4).'-')
            ->and($code)->toMatch('/^[0-9a-f]{4}-[0-9A-HJKMNP-TV-Z]{10}$/');

        inTenant($tenant, function () use ($code): void {
            $correction = Correction::query()->sole();

            expect($correction->public_id)->toBe($code)
                ->and($correction->state)->toBe(ModerationState::Pending)
                ->and($correction->reporter_user_id)->toBeNull()
                ->and($correction->message)->toContain('out of date');
        });
    });
});

it('puts every correction in the corrections queue, not the issues one', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        sendCorrection(null, $path)->assertCreated();

        inTenant($tenant, function (): void {
            $correction = Correction::query()->sole();
            $item = ModerationItem::query()->sole();

            /*
             * A correction nobody can see in a queue is a correction that
             * was thrown away politely — the same failure shape SubmitIssue
             * guards against, and the reason the item is written in the same
             * transaction as the row.
             */
            expect($item->queue)->toBe(ModerationQueue::Corrections)
                ->and($item->subject_type)->toBe(ModerationSubject::Correction)
                ->and($item->subject_id)->toBe($correction->id)
                ->and($item->state)->toBe(ModerationState::Pending)
                ->and($item->due_at)->not->toBeNull();
        });
    });
});

it('records who sent it when they were signed in, and keeps no second address for them', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        sendCorrection($user, $path, ['reporter_contact' => 'someone@example.com'])->assertCreated();

        inTenant($tenant, function () use ($user): void {
            $correction = Correction::query()->sole();

            /*
             * docs/05 §8.3: the contact is "only for signed-out correction
             * requests". Central can already reach this person, and a second
             * copy of their address in a municipality's database is a
             * contact detail held for nothing.
             */
            expect($correction->reporter_user_id)->toBe($user->id)
                ->and($correction->reporter_contact)->toBeNull();
        });
    });
});

it('keeps a signed-out reader a way to be answered, and keeps it encrypted', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        sendCorrection(null, $path, ['reporter_contact' => 'someone@example.com'])->assertCreated();

        inTenant($tenant, function (): void {
            expect(Correction::query()->sole()->reporter_contact)->toBe('someone@example.com');

            /*
             * Through the model it reads back; on disk it must not. Read
             * with raw SQL rather than through Eloquent, because the cast is
             * exactly the thing under test and asking the model would ask
             * the cast whether the cast is working.
             */
            $stored = DB::connection((string) config('tenancy.tenant_connection'))
                ->table('corrections')
                ->value('reporter_contact');

            expect($stored)->not->toBeNull()
                ->and($stored)->not->toContain('someone@example.com');
        });
    });
});

it('works out which report a correction about a report page is about', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();
        $issue = reportBy($tenant, $user);

        sendCorrection(null, $path, [
            'page_url' => "/ne/issue/{$issue->public_id}",
            'message' => 'This report names the wrong street.',
        ])->assertCreated();

        inTenant($tenant, function () use ($issue): void {
            $correction = Correction::query()->sole();

            expect($correction->subject_type)->toBe('issue')
                ->and($correction->subject_id)->toBe($issue->id);
        });
    });
});

it('works out which ward a correction about a ward page is about, and files it under that ward', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        sendCorrection(null, $path, [
            'page_url' => "/ne/ward/{$path}/1",
            'message' => 'The ward office address is wrong.',
        ])->assertCreated();

        inTenant($tenant, function (): void {
            $correction = Correction::query()->sole();
            $ward = TenantAdminUnit::query()
                ->where('ward_number', 1)
                ->sole();

            expect($correction->subject_type)->toBe('admin_unit')
                ->and($correction->subject_id)->toBe($ward->id);

            /*
             * And the queue item carries the ward too, so a moderator
             * filtering by ward sees it. A correction about a page with no
             * ward has none, which the next test covers.
             */
            expect(ModerationItem::query()->sole()->ward_id)->toBe($ward->id);
        });
    });
});

it('leaves the subject empty for a page it cannot resolve, and still records the page', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        // A person page: the record is CENTRAL (docs/12 §13), so a tenant
        // column naming it would point a moderator's screen at a row that is
        // not in the database it will look in.
        sendCorrection(null, $path, [
            'page_url' => "/ne/person/{$path}/some-person",
            'message' => 'This person left the post in Asar.',
        ])->assertCreated();

        inTenant($tenant, function () use ($path): void {
            $correction = Correction::query()->sole();

            expect($correction->subject_type)->toBeNull()
                ->and($correction->subject_id)->toBeNull()
                ->and($correction->page_url)->toBe("/ne/person/{$path}/some-person");

            expect(ModerationItem::query()->sole()->ward_id)->toBeNull();
        });
    });
});

it('ignores a subject the page URL names in another municipality', function (): void {
    withLiveMunicipality(function (Tenant $alpha, string $alphaPath): void {
        withLiveMunicipality(function (Tenant $beta, string $betaPath) use ($alpha, $alphaPath): void {
            $issue = reportBy($beta, User::factory()->create());

            /*
             * A code from BETA, sent to ALPHA. Resolving it would mean going
             * looking in another municipality's database, which docs/12 §4.4
             * forbids in a request handler — and the id would name a row
             * that does not exist where the correction is stored.
             */
            sendCorrection(null, $alphaPath, [
                'page_url' => "/ne/issue/{$issue->public_id}",
                'message' => 'Wrong street.',
            ])->assertCreated();

            inTenant($alpha, function (): void {
                expect(Correction::query()->sole()->subject_type)->toBeNull();
            });

            // And nothing was written into beta.
            inTenant($beta, function (): void {
                expect(Correction::query()->count())->toBe(0);
            });
        });
    });
});

it('refuses a message that is missing, empty or too long', function (array $body, string $field): void {
    withLiveMunicipality(function (Tenant $tenant, string $path) use ($body, $field): void {
        sendCorrection(null, $path, $body)->assertStatus(422)->assertJsonValidationErrors($field);
    });
})->with([
    'no message' => [['message' => ''], 'message'],
    'too long' => [['message' => str_repeat('अ', 2001)], 'message'],
    'no page' => [['page_url' => ''], 'page_url'],
    // A full URL would be an off-site link in a moderator's queue, which is
    // an unreviewed link somebody on the rota will click.
    'an off-site page' => [['page_url' => 'https://example.com/ne/about'], 'page_url'],
    'a source that is not a URL' => [['suggested_source_url' => 'the gazette'], 'suggested_source_url'],
]);

it('stops a flood from one connection and says when it clears', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        config(['corrections.per_fingerprint.per_hour' => 2]);

        sendCorrection(null, $path)->assertCreated();
        sendCorrection(null, $path)->assertCreated();

        $refused = sendCorrection(null, $path);

        $refused->assertStatus(429)
            ->assertJsonPath('type', '/problems/too-many-corrections')
            ->assertHeader('Retry-After');

        // The wait is in the body as well as the header: a fetch wrapper
        // that only reads JSON should not have to reach for headers to tell
        // somebody when to come back.
        expect($refused->json('retry_after'))->toBeGreaterThan(0);

        inTenant($tenant, function (): void {
            expect(Correction::query()->count())->toBe(2);
        });
    });
});

it('does not spend a limit on a correction it refused', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        config(['corrections.per_fingerprint.per_hour' => 2]);

        // Two rejected by validation, then two good ones: if a refusal spent
        // a limit, the second good one would be a 429.
        sendCorrection(null, $path, ['message' => ''])->assertStatus(422);
        sendCorrection(null, $path, ['message' => ''])->assertStatus(422);

        sendCorrection(null, $path)->assertCreated();
        sendCorrection(null, $path)->assertCreated();
    });
});

it('is not stopped by the report kill switch', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        /*
         * The switch exists for a flood of reports about a ward (FR-ISS-10).
         * A municipality that has paused reports still wants to be told its
         * ward office phone number is wrong — and a reader who cannot report
         * is MORE likely to want to tell us something is broken, not less.
         */
        withAdminHost();

        $staff = operatorAdmin();

        // Paused through the real switch, not by writing the row: a test
        // that set the setting by hand would pass even if the switch stopped
        // working, which is the opposite of what it is here to show.
        asStaff($staff, 'PUT', '/staff/settings/issues.submissions_paused', [
            'value' => true,
            'reason' => 'Coordinated spam from one district.',
            'confirm' => true,
        ])->assertOk();

        // Reports are refused ...
        sendReport(User::factory()->create(), $path, 1)->assertStatus(503);

        // ... and a correction still goes through.
        sendCorrection(null, $path)->assertCreated();
    });
});

it('refuses a correction about a municipality that is not published', function (): void {
    /*
     * ResolveTenant's rule, inherited rather than restated: a municipality
     * nobody can read has no page to find a mistake on, and admitting it
     * exists here would leak the onboarding queue that every other endpoint
     * keeps quiet about.
     */
    withTenantDatabase(function (Tenant $tenant): void {
        sendCorrection(null, tenantPath($tenant))->assertNotFound();
    }, tenantWithPublishedWards());
});
