<?php

declare(strict_types=1);

use App\Modules\Accounts\Enums\WardRelationship;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserWard;
use App\Modules\Geography\Models\AdminUnit;
use App\Modules\Issues\Enums\ReportingScope;
use App\Modules\Issues\Models\Issue;
use App\Modules\Tenancy\Actions\ChangeSetting;
use App\Modules\Tenancy\Models\PlatformSetting;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Settings\SettingKey;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The reporting scope (HW-E30-F02-T03; FR-ACC-09, D-012, docs/12 §12.4).
| Acceptance criteria:
|   - the effective scope is the tenant override, otherwise the platform default
|   - saved_wards_only refuses a visitor and a ward still in cooldown, with
|     problem type reporting-scope-restricted
|   - operator admin only; a reason is required; the change is audited;
|     reports already filed are untouched
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/** Central's row for one of this municipality's wards — the same id the tenant holds. */
function centralWard(Tenant $tenant, int $number = 1): AdminUnit
{
    return AdminUnit::query()
        ->where('parent_id', $tenant->admin_unit_id)
        ->where('level', 'ward')
        ->where('ward_number', $number)
        ->sole();
}

/** Sets the platform default straight in the table, as an operator admin's change would. */
function platformScope(ReportingScope $scope): void
{
    PlatformSetting::query()->updateOrCreate(
        ['key' => SettingKey::IssuesReportingScope->value],
        ['value' => $scope->value, 'reason' => 'Set by a test.', 'updated_by' => null],
    );
}

function platformCooldown(int $hours): void
{
    PlatformSetting::query()->updateOrCreate(
        ['key' => SettingKey::IssuesSavedWardCooldownHours->value],
        ['value' => $hours, 'reason' => 'Set by a test.', 'updated_by' => null],
    );
}

/**
 * The body the settings endpoint requires: a value, a reason, and the
 * confirmation the dialog in §12.4 asks for.
 *
 * @return array<string, mixed>
 */
function scopeBody(mixed $value, string $reason = 'Brigading from outside the ward this week.'): array
{
    return ['value' => $value, 'reason' => $reason, 'confirm' => true];
}

// -- which value is in force -------------------------------------------------

it('lets anyone report anywhere by default', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        // No saved ward at all: a visitor, which `any_ward` exists to allow.
        sendReport(User::factory()->create(), $path, 1)->assertCreated();
    });
});

it('refuses a visitor once the platform default is saved wards only', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);

        $refused = sendReport(User::factory()->create(), $path, 1);

        $refused->assertStatus(403);

        expect($refused->headers->get('Content-Type'))->toContain('application/problem+json')
            ->and($refused->json('type'))->toBe('/problems/reporting-scope-restricted')
            ->and($refused->json('reason'))->toBe('ward_not_saved')
            // Nothing to wait for: this one is fixed by saving the ward.
            ->and($refused->json('available_from'))->toBeNull()
            ->and($refused->json('detail'))->toContain('My wards');

        expect(inTenant($tenant, fn () => Issue::query()->count()))->toBe(0);
    });
});

it('lets a municipality open itself up again while the platform default is narrow', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);

        /*
         * The override rule, in the direction that matters. Unlike the kill
         * switch, which is an OR, the scope describes how a municipality
         * works: one that says `any_ward` means it, and an operator who
         * wants to narrow everything narrows the default and leaves the
         * exceptions alone (§12.4).
         */
        app(ChangeSetting::class)->tenant(
            $tenant,
            SettingKey::IssuesReportingScope,
            ReportingScope::AnyWard->value,
            'This municipality asked to stay open.',
            operatorAdmin()->id,
        );

        sendReport(User::factory()->create(), $path, 1)->assertCreated();
    });
});

it('lets one municipality narrow itself while the rest stay open', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        app(ChangeSetting::class)->tenant(
            $tenant,
            SettingKey::IssuesReportingScope,
            ReportingScope::SavedWardsOnly->value,
            'A harassment campaign is running here.',
            operatorAdmin()->id,
        );

        sendReport(User::factory()->create(), $path, 1)->assertStatus(403);

        /*
         * The second municipality, live at the same time, is untouched: the
         * override is a row in the first one's own database and nothing
         * central read it.
         */
        withLiveMunicipality(function (Tenant $other, string $otherPath): void {
            sendReport(User::factory()->create(), $otherPath, 1)->assertCreated();
        });
    });
});

// -- the cooldown ------------------------------------------------------------

it('refuses a ward saved too recently, and says when it becomes usable', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);
        platformCooldown(72);

        $user = User::factory()->create();
        $saved = UserWard::factory()->forUser($user)->inWard(centralWard($tenant))->create([
            'created_at' => now()->subHours(10),
        ]);

        $refused = sendReport($user, $path, 1);

        $refused->assertStatus(403);

        expect($refused->json('reason'))->toBe('ward_in_cooldown')
            /*
             * The date §12.4 rule 2 insists on. In the body as a timestamp,
             * not only inside the sentence: the screen renders it in the
             * reader's own language, and parsing an English date back out of
             * prose is not something a client should have to do.
             */
            ->and($refused->json('available_from'))
            ->toBe($saved->created_at->addHours(72)->toIso8601String());
    });
});

it('accepts a report about a ward saved long enough ago', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);
        platformCooldown(72);

        $user = User::factory()->create();
        UserWard::factory()->forUser($user)->inWard(centralWard($tenant))->create([
            'created_at' => now()->subHours(73),
        ]);

        sendReport($user, $path, 1)->assertCreated();
    });
});

it('treats a cooldown of zero as "saved is enough"', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);
        platformCooldown(0);

        $user = User::factory()->create();
        UserWard::factory()->forUser($user)->inWard(centralWard($tenant))->create(['created_at' => now()]);

        /*
         * A legitimate configuration, not a disabled one: the ward still has
         * to be saved, just not in advance. Zero and "scope off" are
         * different answers and the gate must not confuse them.
         */
        sendReport($user, $path, 1)->assertCreated();
    });
});

it('measures the cooldown from the first time the ward was saved', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);
        platformCooldown(72);

        $user = User::factory()->create();
        $ward = centralWard($tenant);

        UserWard::factory()->forUser($user)->inWard($ward)->create([
            'relationship' => WardRelationship::PermanentAddress->value,
            'created_at' => now()->subDays(30),
        ]);

        /*
         * "I also work here", added today. One ward, two true relationships
         * — and the newer one must not restart a cooldown the older one
         * served years ago, which is what counting the latest row would do.
         */
        UserWard::factory()->forUser($user)->inWard($ward)->create([
            'relationship' => WardRelationship::Workplace->value,
            'created_at' => now(),
        ]);

        sendReport($user, $path, 1)->assertCreated();
    });
});

it('keeps a ward saved in one municipality from opening another', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);
        platformCooldown(0);

        $user = User::factory()->create();

        // Ward 2 of this same municipality, saved; the report is about ward 1.
        UserWard::factory()->forUser($user)->inWard(centralWard($tenant, 2))->create(['created_at' => now()]);

        $refused = sendReport($user, $path, 1);

        $refused->assertStatus(403);
        expect($refused->json('reason'))->toBe('ward_not_saved');
    });
});

// -- what a scope change does not do -----------------------------------------

it('leaves reports already filed exactly where they were', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();

        sendReport($user, $path, 1)->assertCreated();

        platformScope(ReportingScope::SavedWardsOnly);

        /*
         * §12.4 rule 4. Narrowing the scope narrows what may be ADDED;
         * pending reports stay in the queue and published ones stay public.
         * The new submission is refused in the same breath, which is what
         * makes this assertion about the old one worth making.
         */
        sendReport($user, $path, 1)->assertStatus(403);

        expect(inTenant($tenant, fn (): int => Issue::query()->count()))->toBe(1);
    });
});

// -- what the form is told ---------------------------------------------------

it('tells the report form the municipality rule before anybody picks a ward', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        platformScope(ReportingScope::SavedWardsOnly);
        platformCooldown(48);

        $response = testCase()->getJson(rtrim((string) config('app.url'), '/')."/api/v1/wards/{$path}/1/issues/new");

        $response->assertOk()
            ->assertJsonPath('data.reporting.scope', 'saved_wards_only')
            ->assertJsonPath('data.reporting.requires_saved_ward', true)
            ->assertJsonPath('data.reporting.saved_ward_cooldown_hours', 48);

        /*
         * The rule, never the verdict. This endpoint has no session, and an
         * answer about whether a named account has saved a named ward would
         * be a way of asking exactly that about anybody.
         */
        $reporting = $response->json('data.reporting');

        expect(is_array($reporting) ? array_keys($reporting) : [])
            ->toEqualCanonicalizing(['scope', 'requires_saved_ward', 'saved_ward_cooldown_hours']);
    });
});
