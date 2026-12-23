<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Media\Actions\PublishIssueMedia;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Enums\MediaVisibility;
use App\Modules\Media\Models\Media;
use App\Modules\Moderation\Models\ModerationItem;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| A photograph and the report it belongs to (HW-E12-F01-T03; FR-MED-03).
| Acceptance criteria:
|   - unapproved media is not reachable publicly
|   - media keys always sit under the owning municipality's prefix
|
| The first is asked of three places at once, because any one of them alone
| would be a false reassurance: the row's visibility, the public bucket's
| contents, and what the public API actually answers. A photograph is
| unreachable when all three say so.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    withAdminHost();
    config(['turnstile.secret_key' => '']);

    /*
     * Two fake disks, standing in for the two R2 buckets. `local` is the
     * private one and `public` the reachable one, which is exactly what the
     * defaults in config/media.php say — so these tests exercise the same
     * two-disk arrangement a deployment runs, with the driver swapped.
     */
    Storage::fake('local');
    Storage::fake('public');

    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);
});

/**
 * The one photograph of a report that has exactly one.
 *
 * @param  list<Media>  $photos
 */
function sole(array $photos): Media
{
    expect($photos)->toHaveCount(1);

    return $photos[0];
}

/** A public-host URL, named rather than relative: see uploadUrl() for why. */
function publicUrl(string $path): string
{
    return rtrim((string) config('app.url'), '/').$path;
}

/** A member of staff who may decide reports in this municipality. */
function photoModerator(Tenant $tenant): StaffUser
{
    $staff = StaffUser::factory()->twoFactorConfirmed()->create();

    app(DeclareAffiliation::class)->handle($staff, false, null);
    app(GrantTenantRole::class)->handle(operatorAdmin(), $staff, $tenant, TenantRole::Moderator);

    return $staff;
}

/** Uploads one photograph as this citizen and returns its id. */
function uploadPhoto(Tenant $tenant, User $citizen, string $name = 'pothole.jpg'): string
{
    return (string) testCase()->actingAs($citizen, 'web')
        ->post(uploadUrl($tenant), ['photo' => photoWithGps($name)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');
}

/**
 * The whole journey up to a report awaiting review, with photographs on it.
 *
 * @return array{0: User, 1: Issue, 2: ModerationItem}
 */
function reportWithPhotos(Tenant $tenant, string $path, int $count = 1): array
{
    $citizen = User::factory()->create();

    $ids = [];

    for ($i = 0; $i < $count; $i++) {
        $ids[] = uploadPhoto($tenant, $citizen, "photo-{$i}.jpg");
    }

    sendReport($citizen, $path, 1, ['media_ids' => $ids])->assertCreated();

    [$issue, $item] = inTenant($tenant, fn (): array => [
        Issue::query()->latest('submitted_at')->firstOrFail(),
        ModerationItem::query()->latest('created_at')->firstOrFail(),
    ]);

    return [$citizen, $issue, $item];
}

/**
 * Approves (or otherwise decides) a report the way a moderator does.
 *
 * @param  array<string, mixed>  $extra  further fields the decision takes
 */
function decidePhotoReport(Tenant $tenant, ModerationItem $item, string $decision, array $extra = []): void
{
    asStaff(
        photoModerator($tenant),
        'post',
        "/staff/tenants/{$tenant->tenant_key}/moderation/items/{$item->id}/decisions",
        ['decision' => $decision, ...$extra],
    )->assertSuccessful();
}

/**
 * The photographs a report carries, in the order it carries them.
 *
 * @return list<Media>
 */
function photosOf(Tenant $tenant, Issue $issue): array
{
    return inTenant($tenant, fn (): array => Media::query()
        ->where('issue_id', $issue->id)
        ->orderBy('position')
        ->get()
        ->all());
}

// -- attaching ---------------------------------------------------------------

it('claims the photographs a report names, in order, and leaves them private', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $issue] = reportWithPhotos($tenant, $path, count: 3);

        $photos = photosOf($tenant, $issue);

        expect($photos)->toHaveCount(3)
            ->and(array_map(fn (Media $photo): int => $photo->position, $photos))->toBe([0, 1, 2]);

        foreach ($photos as $photo) {
            expect($photo->visibility)->toBe(MediaVisibility::Private)
                ->and($photo->issue_id)->toBe($issue->id);
        }
    });
});

it('refuses a photograph somebody else uploaded, and files no report', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $stranger = User::factory()->create();
        $theirs = uploadPhoto($tenant, $stranger);

        $mine = User::factory()->create();

        sendReport($mine, $path, 1, ['media_ids' => [$theirs]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['media_ids']);

        /*
         * The whole submission rolled back, which is the point of attaching
         * inside the transaction: a report filed without the photograph its
         * author chose is not the report they wrote.
         */
        expect(inTenant($tenant, fn (): int => Issue::query()->count()))->toBe(0)
            ->and(inTenant($tenant, fn (): ?string => Media::query()->sole()->issue_id))->toBeNull();
    });
});

it('refuses a photograph that another report already carries', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $citizen = User::factory()->create();
        $photo = uploadPhoto($tenant, $citizen);

        sendReport($citizen, $path, 1, ['media_ids' => [$photo]])->assertCreated();

        sendReport($citizen, $path, 2, ['media_ids' => [$photo]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['media_ids']);

        expect(inTenant($tenant, fn (): int => Issue::query()->count()))->toBe(1);
    });
});

it('refuses more photographs than a report may carry', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $citizen = User::factory()->create();

        $ids = [];

        for ($i = 0; $i <= (int) config('media.max_per_issue'); $i++) {
            $ids[] = (string) Str::uuid();
        }

        sendReport($citizen, $path, 1, ['media_ids' => $ids])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['media_ids']);

        expect(inTenant($tenant, fn (): int => Issue::query()->count()))->toBe(0);
    });
});

// -- private until approved (FR-MED-03) --------------------------------------

it('keeps a pending report’s photographs out of the public bucket and out of the public API', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $issue] = reportWithPhotos($tenant, $path);

        $photo = sole(photosOf($tenant, $issue));

        expect($photo->status)->toBe(MediaStatus::Ready)
            ->and($photo->visibility)->toBe(MediaVisibility::Private)
            ->and($photo->variantKeys())->not->toBeEmpty();

        foreach ($photo->variantKeys() as $key) {
            expect(Storage::disk('local')->exists($key))->toBeTrue()
                // The whole requirement, in one assertion.
                ->and(Storage::disk('public')->exists($key))->toBeFalse();
        }

        // And the report itself is not readable at all while it is pending,
        // so there is no response for a photograph to appear in.
        testCase()->getJson(publicUrl("/api/v1/wards/{$path}/1/issues/{$issue->public_id}"))->assertNotFound();
    });
});

it('publishes the photographs when the report is approved, and only then', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $issue, $item] = reportWithPhotos($tenant, $path, count: 2);

        $before = photosOf($tenant, $issue);

        foreach ($before as $photo) {
            foreach ($photo->variantKeys() as $key) {
                expect(Storage::disk('public')->exists($key))->toBeFalse();
            }
        }

        decidePhotoReport($tenant, $item, 'approve');

        $after = photosOf($tenant, $issue);

        foreach ($after as $photo) {
            expect($photo->visibility)->toBe(MediaVisibility::Public);

            foreach ($photo->variantKeys() as $key) {
                expect(Storage::disk('public')->exists($key))->toBeTrue()
                    // The private copy stays: the public bucket is a copy to
                    // be revoked, not the only one left.
                    ->and(Storage::disk('local')->exists($key))->toBeTrue();
            }
        }

        $response = testCase()->getJson(publicUrl("/api/v1/wards/{$path}/1/issues/{$issue->public_id}"))->assertOk();

        expect($response->json('data.photographs'))->toHaveCount(2)
            ->and($response->json('data.photographs.0.variants.sm.url'))->toBeString()
            ->and($response->json('data.photographs.0.variants.lg.width'))->toBeInt();
    });
});

it('takes the photographs back when an approved report is archived', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $issue, $item] = reportWithPhotos($tenant, $path);

        decidePhotoReport($tenant, $item, 'approve');

        $keys = sole(photosOf($tenant, $issue))->variantKeys();

        foreach ($keys as $key) {
            expect(Storage::disk('public')->exists($key))->toBeTrue();
        }

        /*
         * Archived, not re-rejected: a settled item has two ways back, and a
         * report that was approved and should no longer be shown is archived
         * (RecordModerationDecision). It is the realistic way a published
         * photograph is taken down, which makes it the right thing to test.
         */
        decidePhotoReport($tenant, $item, 'archive', ['note' => 'No longer worth showing on the ward page.']);

        $photo = sole(photosOf($tenant, $issue));

        expect($photo->visibility)->toBe(MediaVisibility::Private);

        foreach ($keys as $key) {
            expect(Storage::disk('public')->exists($key))->toBeFalse()
                // Still in private storage: a rejection is not a deletion,
                // and an appeal needs the photograph to still exist.
                ->and(Storage::disk('local')->exists($key))->toBeTrue();
        }

        testCase()->getJson(publicUrl("/api/v1/wards/{$path}/1/issues/{$issue->public_id}"))->assertNotFound();
    });
});

it('refuses, in the database, to mark a photograph public without a report behind it', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        $citizen = User::factory()->create();
        $id = uploadPhoto($tenant, $citizen);

        /*
         * Straight SQL, past every action and model in the application. The
         * CHECK is the last line of FR-MED-03: whatever a future code path
         * believes, an unattached photograph cannot be made public.
         */
        inTenant($tenant, function () use ($id): void {
            expectRejectedByTenantDatabase(
                fn () => DB::connection((string) config('tenancy.tenant_connection'))
                    ->update('UPDATE media SET visibility = ? WHERE id = ?', ['public', $id]),
            );
        });
    });
});

// -- tenant prefixes ---------------------------------------------------------

it('keeps every object key under the owning municipality’s prefix, on both disks', function (): void {
    withLiveMunicipality(function (Tenant $alpha, string $alphaPath): void {
        [, $alphaIssue, $alphaItem] = reportWithPhotos($alpha, $alphaPath, count: 2);
        decidePhotoReport($alpha, $alphaItem, 'approve');

        withLiveMunicipality(function (Tenant $beta, string $betaPath) use ($alpha, $alphaIssue): void {
            [, $betaIssue, $betaItem] = reportWithPhotos($beta, $betaPath);
            decidePhotoReport($beta, $betaItem, 'approve');

            $pairs = [
                [$alpha, $alphaIssue],
                [$beta, $betaIssue],
            ];

            foreach ($pairs as [$tenant, $issue]) {
                $expected = "tenants/{$tenant->tenant_key}/media/";

                foreach (photosOf($tenant, $issue) as $photo) {
                    expect($photo->storage_prefix)->toStartWith($expected);

                    foreach ($photo->variantKeys() as $key) {
                        expect($key)->toStartWith($expected);
                    }
                }
            }

            /*
             * And the disks agree: every object either bucket holds belongs
             * to one of the two municipalities, and none of them sits
             * outside a `tenants/{key}/` prefix. Asserted over the files
             * themselves rather than over the rows, because the rows are
             * what wrote them and would repeat their own mistake.
             */
            $keys = [...Storage::disk('local')->allFiles(), ...Storage::disk('public')->allFiles()];

            expect($keys)->not->toBeEmpty();

            foreach ($keys as $key) {
                expect($key)->toMatch(
                    "#^tenants/({$alpha->tenant_key}|{$beta->tenant_key})/media/[0-9a-f-]{36}/#",
                );
            }
        });
    });
});

// -- who may look at one before it is published ------------------------------

it('serves a pending photograph to a moderator of that municipality and to nobody else', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $issue] = reportWithPhotos($tenant, $path);

        $photo = sole(photosOf($tenant, $issue));
        $url = "/staff/tenants/{$tenant->tenant_key}/media/{$photo->id}/sm";

        asStaff(photoModerator($tenant), 'get', $url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('Cache-Control', 'no-store, private');

        /*
         * A member of staff with no membership here. 404 and not 403:
         * ResolveStaffTenant answers the same for every municipality they
         * cannot work in, so that the staff API cannot be used to map which
         * municipalities exist.
         */
        asStaff(plainStaff(), 'get', $url)->assertNotFound();
    });
});

it('serves a pending photograph to its own reporter and 404s for another citizen', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$reporter, $issue] = reportWithPhotos($tenant, $path);

        $photo = sole(photosOf($tenant, $issue));
        $url = publicUrl("/api/v1/me/issues/{$issue->public_id}/photos/{$photo->id}/sm");

        testCase()->actingAs($reporter, 'web')->get($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        testCase()->actingAs(User::factory()->create(), 'web')->get($url)->assertNotFound();
        // Signed out: the same 404 the report itself gives, because this
        // route exists only inside somebody's own account.
        testCase()->get($url)->assertNotFound();
    });
});

it('tells a reporter what state each of their photographs is in', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [$reporter, $issue] = reportWithPhotos($tenant, $path, count: 2);

        $response = testCase()->actingAs($reporter, 'web')
            ->getJson(publicUrl("/api/v1/me/issues/{$issue->public_id}"))
            ->assertOk();

        expect($response->json('data.photographs'))->toHaveCount(2)
            ->and($response->json('data.photographs.0.status'))->toBe(MediaStatus::Ready->value)
            // No URL in the body: the bytes come from the route above, which
            // re-checks the session every time.
            ->and($response->json('data.photographs.0.url'))->toBeNull();
    });
});

it('shows a moderator the photographs on the item they are deciding, without links', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, , $item] = reportWithPhotos($tenant, $path, count: 2);

        $response = asStaff(
            photoModerator($tenant),
            'get',
            "/staff/tenants/{$tenant->tenant_key}/moderation/items/{$item->id}",
        )->assertOk();

        expect($response->json('data.subject.photographs'))->toHaveCount(2)
            ->and($response->json('data.subject.photographs.0.status'))->toBe(MediaStatus::Ready->value)
            ->and($response->json('data.subject.photographs.0.url'))->toBeNull();
    });
});

// -- the late arrival --------------------------------------------------------

it('publishes a photograph that finished processing after the report was approved', function (): void {
    withLiveMunicipality(function (Tenant $tenant, string $path): void {
        [, $issue, $item] = reportWithPhotos($tenant, $path);

        decidePhotoReport($tenant, $item, 'approve');

        /*
         * A second photograph, processed only now — the shape of a worker
         * that ran after the moderator did. It is attached straight to the
         * approved report, because the race this closes is exactly the one
         * the submission path cannot produce on its own.
         */
        $late = inTenant($tenant, function () use ($issue): Media {
            $media = Media::query()->where('issue_id', $issue->id)->sole();

            $copy = new Media;
            $copy->forceFill([
                'id' => (string) Str::uuid(),
                'issue_id' => $issue->id,
                'position' => 1,
                'status' => MediaStatus::Uploaded->value,
                'visibility' => MediaVisibility::Private->value,
                'mime' => 'image/jpeg',
                'byte_size' => $media->byte_size,
                'width' => $media->width,
                'height' => $media->height,
                'storage_prefix' => str_replace($media->id, (string) Str::uuid(), $media->storage_prefix),
                'original_key' => null,
                'variants' => [],
            ])->save();

            return $copy;
        });

        // Give it the bytes a finished upload would have, then run the tail
        // of the job that publishes a late arrival.
        $key = $late->storage_prefix.'/sm.webp';
        Storage::disk('local')->put($key, 'not-really-webp-but-bytes');

        inTenant($tenant, function () use ($late, $key): void {
            $row = Media::query()->findOrFail($late->id);
            $row->forceFill([
                'status' => MediaStatus::Ready->value,
                'variants' => ['sm' => ['key' => $key, 'width' => 480, 'height' => 320, 'bytes' => 25]],
                'processed_at' => now(),
            ])->save();

            app(PublishIssueMedia::class)->publishIfApproved($row);
        });

        expect(Storage::disk('public')->exists($key))->toBeTrue()
            ->and(inTenant($tenant, fn (): MediaVisibility => Media::query()->findOrFail($late->id)->visibility))
            ->toBe(MediaVisibility::Public);
    });
});
