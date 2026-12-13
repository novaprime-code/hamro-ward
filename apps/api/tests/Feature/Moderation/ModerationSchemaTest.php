<?php

declare(strict_types=1);

use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
| The rules the DATABASE keeps about moderation (docs/05 §8.1–8.2).
|
| The state machine already refuses all of these, and that is where a
| moderator meets them. These tests are about the second line: a backfill
| script, a console session or a future action that writes the tables
| directly. A rule that only exists in PHP is a rule that holds until the
| first person in a hurry.
*/

/** One item in the initialized tenant, with no subject that has to exist. */
function anItem(?string $wardId = null): ModerationItem
{
    return ModerationItem::query()->create([
        'subject_type' => 'issue',
        'subject_id' => (string) Str::uuid(),
        'queue' => 'issues',
        'state' => 'pending',
        'ward_id' => $wardId,
    ]);
}

/** @param  array<string, mixed>  $overrides */
function insertDecision(string $itemId, array $overrides = []): void
{
    DB::connection((string) config('tenancy.tenant_connection'))
        ->table('moderation_decisions')
        ->insert([
            'id' => (string) Str::uuid(),
            'moderation_item_id' => $itemId,
            'decision' => 'approve',
            'proposes' => null,
            'reason_code' => null,
            'note' => null,
            'actor_staff_id' => (string) Str::uuid(),
            ...$overrides,
        ]);
}

it('allows one item per subject and no more', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $item = anItem();

            /*
             * A retried submission, or a backfill run twice, must not produce
             * two items to decide separately — one approved and one still
             * pending is a report in two states at once.
             */
            expectRejectedByTenantDatabase(fn () => ModerationItem::query()->create([
                'subject_type' => $item->subject_type,
                'subject_id' => $item->subject_id,
                'queue' => 'issues',
                'state' => 'pending',
            ]));
        });
    });
});

it('refuses an item in a state, queue or subject type nothing reads', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            foreach ([
                ['state' => 'half_approved'],
                ['queue' => 'inbox'],
                ['subject_type' => 'blog_post'],
            ] as $bad) {
                expectRejectedByTenantDatabase(fn () => DB::connection((string) config('tenancy.tenant_connection'))
                    ->table('moderation_items')
                    ->insert([
                        'id' => (string) Str::uuid(),
                        'subject_type' => 'issue',
                        'subject_id' => (string) Str::uuid(),
                        'queue' => 'issues',
                        'state' => 'pending',
                        'is_restricted' => false,
                        'priority' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                        ...$bad,
                    ]));
            }
        });
    });
});

it('refuses an item filed against something that is not a ward of this municipality', function (): void {
    // A municipality with wards it has actually published, because the trigger
    // asks the tenant's own admin_units what a ward is.
    withLiveMunicipality(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            [$ward, $localLevel] = tenantSeatContext();

            // A ward of this municipality: fine. Its local level: not a ward.
            expect(anItem($ward)->ward_id)->toBe($ward);

            expectRejectedByTenantDatabase(fn () => anItem($localLevel));
            expectRejectedByTenantDatabase(fn () => anItem((string) Str::uuid()));

            // An item about the municipality itself has no ward at all.
            expect(anItem()->ward_id)->toBeNull();
        });
    });
});

it('refuses a decision whose proposal does not match its kind', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $item = anItem();

            // A plain approval that also claims to propose something.
            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, ['proposes' => 'approve']));

            // A proposal that does not say what it proposes — the row that
            // would make a later confirmation unreadable.
            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, [
                'decision' => 'request_second_approval',
            ]));

            // A proposal of something that settles nothing.
            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, [
                'decision' => 'request_second_approval',
                'proposes' => 'needs_review',
            ]));
        });
    });
});

it('refuses a refusal with no reason code, however it is written', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $item = anItem();

            // FR-MOD-06 at the table, not only in the action.
            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, ['decision' => 'reject']));
            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, ['decision' => 'flag']));
            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, ['decision' => 'decline_confirmation']));

            // Including a PROPOSED rejection: the confirmer is being asked
            // whether this refusal, for this reason, is right.
            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, [
                'decision' => 'request_second_approval',
                'proposes' => 'reject',
            ]));

            insertDecision($item->id, [
                'decision' => 'request_second_approval',
                'proposes' => 'reject',
                'reason_code' => 'spam',
            ]);

            expect($item->decisions()->count())->toBe(1);
        });
    });
});

it('refuses an unknown reason code and an unreasonable note', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $item = anItem();

            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, [
                'decision' => 'reject',
                'reason_code' => 'i_did_not_like_it',
            ]));

            expectRejectedByTenantDatabase(fn () => insertDecision($item->id, [
                'note' => str_repeat('a', 2001),
            ]));
        });
    });
});

it('will not let a decided item be deleted to take its decisions with it', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $item = anItem();
            insertDecision($item->id);

            /*
             * restrictOnDelete, not cascade. Deleting the item to make its
             * decisions disappear is the one thing the append-only trigger
             * cannot stop on its own, so the foreign key stops it instead.
             */
            expectRejectedByTenantDatabase(fn () => ModerationItem::query()->whereKey($item->id)->delete());
        });
    });
});

it('refuses an update or a delete of a decision, whoever writes it', function (): void {
    withTenantDatabase(function (Tenant $tenant): void {
        inTenant($tenant, function (): void {
            $item = anItem();
            insertDecision($item->id, ['decision' => 'reject', 'reason_code' => 'spam']);

            $decisions = fn () => DB::connection((string) config('tenancy.tenant_connection'))
                ->table('moderation_decisions');

            expectRejectedByTenantDatabase(fn () => $decisions()->update(['reason_code' => 'duplicate']));
            expectRejectedByTenantDatabase(fn () => $decisions()->delete());
            expectRejectedByTenantDatabase(fn () => DB::connection((string) config('tenancy.tenant_connection'))
                ->statement('TRUNCATE moderation_decisions'));

            expect($decisions()->count())->toBe(1);
        });
    });
});
