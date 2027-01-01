<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\EraseAccountFromTenant;
use App\Modules\Accounts\Models\User;
use App\Modules\Corrections\Models\Correction;
use App\Modules\Corrections\Models\CorrectionNote;
use App\Modules\Corrections\Notifications\CorrectionDecided;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Staff\Actions\DeclareAffiliation;
use App\Modules\Staff\Actions\GrantTenantRole;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Models\OutboxEvent;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/*
| What happens after a correction is decided: its sender is told
| (HW-E15-F02-T02) and the page can say what changed (HW-E15-F02-T04,
| FR-COR-03).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
    Notification::fake();
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

function outcomeStaff(Tenant $tenant, bool $affiliated = false, TenantRole $role = TenantRole::Moderator): StaffUser
{
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();

    app(DeclareAffiliation::class)->handle($staff, $affiliated, $affiliated ? ['party_id' => (string) Str::uuid()] : null);
    app(GrantTenantRole::class)->handle(operatorAdmin(), $staff, $tenant, $role);

    return $staff;
}

/** @param  array<string, mixed>  $body */
function sentCorrection(Tenant $tenant, string $path, array $body = [], ?User $user = null): ModerationItem
{
    sendCorrection($user, $path, $body)->assertCreated();

    return inTenant($tenant, fn (): ModerationItem => ModerationItem::query()->sole());
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function onCorrection(StaffUser $staff, Tenant $tenant, ModerationItem $item, string $method, string $what, array $body = []): TestResponse
{
    return asStaff($staff, $method, "/staff/tenants/{$tenant->tenant_key}/moderation/items/{$item->id}/{$what}", $body);
}

const NOTE = ['summary_ne' => 'फोन नम्बर सच्याइयो।', 'summary_en' => 'The phone number was corrected.'];

it('tells the address left on the form, once, and then forgets it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $item = sentCorrection($tenant, $path, ['page_url' => '/en/about', 'reporter_contact' => 'sita@example.com']);
        $moderator = outcomeStaff($tenant);

        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'approve', 'note' => 'Checked by phone.'])
            ->assertCreated();
        drain($tenant);

        Notification::assertSentOnDemand(
            CorrectionDecided::class,
            function (CorrectionDecided $mail, array $channels, AnonymousNotifiable $to): bool {
                $text = (string) $mail->toMail($to)->render();

                return $to->routes['mail'] === 'sita@example.com'
                    && $mail->outcome === ModerationState::Approved
                    && str_contains($text, 'agreed with you')
                    // Neither side's words travel by email.
                    && ! str_contains($text, 'out of date')
                    && ! str_contains($text, 'Checked by phone');
            },
        );

        inTenant($tenant, function (): void {
            $correction = Correction::query()->sole();

            expect($correction->reporter_contact)->toBeNull()
                ->and($correction->reply_sent_at)->not->toBeNull();
        });

        // Reopened and settled the other way: they are not written to again.
        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'needs_review'])->assertCreated();
        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'archive'])->assertCreated();
        drain($tenant);

        Notification::assertSentOnDemandTimes(CorrectionDecided::class, 1);
    });
});

it('writes to the account when a signed-in reader sent it, in their language', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create(['preferred_locale' => 'en']);
        $item = sentCorrection($tenant, $path, [], $user);

        onCorrection(outcomeStaff($tenant), $tenant, $item, 'post', 'decisions', ['decision' => 'reject', 'reason_code' => 'duplicate'])
            ->assertCreated();
        drain($tenant);

        Notification::assertSentOnDemand(
            CorrectionDecided::class,
            fn (CorrectionDecided $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $user->email
                && $mail->locale === 'en'
                && $mail->outcome === ModerationState::Rejected,
        );
    });
});

it('writes to nobody while undecided, without an address, or at something that is not one', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $item = sentCorrection($tenant, $path);
        $moderator = outcomeStaff($tenant);

        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'needs_review'])->assertCreated();
        drain($tenant);

        // From before the form asked for an email address.
        inTenant($tenant, fn () => Correction::query()->sole()->forceFill(['reporter_contact' => '9841000000'])->save());

        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'approve'])->assertCreated();
        drain($tenant);

        Notification::assertNothingSent();
        expect(inTenant($tenant, fn (): int => OutboxEvent::query()->pending()->count()))->toBe(0);
    });
});

it('asks for an email address and nothing else', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        sendCorrection(null, $path, ['reporter_contact' => '9841000000'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reporter_contact');
    });
});

it('unlinks a correction from an erased account', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $user = User::factory()->create();
        sentCorrection($tenant, $path, [], $user);

        inTenant($tenant, function () use ($user): void {
            app(EraseAccountFromTenant::class)->handle($user->id);

            expect(Correction::query()->sole()->reporter_user_id)->toBeNull();
        });
    });
});

it('puts a note on the ward page once the correction is accepted', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $item = sentCorrection($tenant, $path, ['page_url' => "/ne/ward/{$path}/1"]);
        $moderator = outcomeStaff($tenant);

        onCorrection($moderator, $tenant, $item, 'put', 'note', NOTE)->assertConflict();
        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'approve'])->assertCreated();

        $this->getJson("/api/v1/wards/{$path}/1")->assertOk()->assertJsonPath('data.corrections', []);

        onCorrection($moderator, $tenant, $item, 'put', 'note', ['summary_en' => 'Only one language.'])
            ->assertUnprocessable()->assertJsonValidationErrors('summary_ne');

        onCorrection($moderator, $tenant, $item, 'put', 'note', NOTE)->assertOk()
            ->assertJsonPath('data.subject.public_note.summary_en', NOTE['summary_en']);

        // Writing it again replaces it.
        onCorrection($moderator, $tenant, $item, 'put', 'note', [...NOTE, 'summary_en' => 'The office phone number was corrected.'])->assertOk();

        $this->getJson("/api/v1/wards/{$path}/1")->assertOk()
            ->assertJsonCount(1, 'data.corrections')
            ->assertJsonPath('data.corrections.0.summary.ne', NOTE['summary_ne'])
            ->assertJsonPath('data.corrections.0.summary.en', 'The office phone number was corrected.')
            ->assertJsonMissingPath('data.corrections.0.written_by');

        $this->getJson("/api/v1/wards/{$path}/2")->assertOk()->assertJsonPath('data.corrections', []);

        // Every event is one central knows what to do with.
        drain($tenant);
        expect(inTenant($tenant, fn (): int => OutboxEvent::query()->pending()->count()))->toBe(0);

        // Reopening the correction takes its note down; accepting puts it back.
        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'needs_review'])->assertCreated();
        $this->getJson("/api/v1/wards/{$path}/1")->assertJsonPath('data.corrections', []);
        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'approve'])->assertCreated();
        $this->getJson("/api/v1/wards/{$path}/1")->assertJsonCount(1, 'data.corrections');

        onCorrection($moderator, $tenant, $item, 'delete', 'note')->assertOk()->assertJsonPath('data.subject.public_note', null);
        expect(inTenant($tenant, fn (): int => CorrectionNote::query()->count()))->toBe(0);
    });
});

it('takes no note about a page that holds no record', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $item = sentCorrection($tenant, $path, ['page_url' => '/ne/about']);
        $moderator = outcomeStaff($tenant);
        onCorrection($moderator, $tenant, $item, 'post', 'decisions', ['decision' => 'approve'])->assertCreated();

        onCorrection($moderator, $tenant, $item, 'put', 'note', NOTE)->assertConflict();
    });
});

it('does not let an affiliated moderator or a viewer write one', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $item = sentCorrection($tenant, $path, ['page_url' => "/ne/ward/{$path}/1"]);
        onCorrection(outcomeStaff($tenant), $tenant, $item, 'post', 'decisions', ['decision' => 'approve'])->assertCreated();

        onCorrection(outcomeStaff($tenant, affiliated: true), $tenant, $item, 'put', 'note', NOTE)->assertConflict();
        onCorrection(outcomeStaff($tenant, role: TenantRole::Viewer), $tenant, $item, 'put', 'note', NOTE)->assertForbidden();
    });
});

it('keeps a note inside its own municipality', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $item = sentCorrection($tenant, $path, ['page_url' => "/ne/ward/{$path}/1"]);
        onCorrection(outcomeStaff($tenant), $tenant, $item, 'post', 'decisions', ['decision' => 'approve'])->assertCreated();

        withLiveMunicipality(function (Tenant $other) use ($tenant, $item): void {
            $outsider = outcomeStaff($other);

            foreach (['put', 'delete'] as $method) {
                // Not a member there, and the item is not in their own.
                onCorrection($outsider, $tenant, $item, $method, 'note', NOTE)->assertNotFound();
                onCorrection($outsider, $other, $item, $method, 'note', NOTE)->assertNotFound();
            }
        });

        expect(inTenant($tenant, fn (): int => CorrectionNote::query()->count()))->toBe(0);
    });
});
