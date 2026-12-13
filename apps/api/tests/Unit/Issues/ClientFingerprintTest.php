<?php

declare(strict_types=1);

use App\Modules\Issues\Support\ClientFingerprint;
use Illuminate\Support\Carbon;

/*
| The client fingerprint (NFR-PRV-02): a salted hash of address and user
| agent whose salt rotates every 30 days.
*/

it('is the same for one client inside a window', function (): void {
    $morning = Carbon::parse('2026-11-18 10:00:00');

    expect(ClientFingerprint::hash('203.0.113.9', 'Chrome/1', $morning))
        ->toBe(ClientFingerprint::hash('203.0.113.9', 'Chrome/1', $morning->copy()->addHours(6)));
});

it('differs for a different address or a different browser', function (): void {
    $at = Carbon::parse('2026-11-18 10:00:00');
    $one = ClientFingerprint::hash('203.0.113.9', 'Chrome/1', $at);

    expect(ClientFingerprint::hash('203.0.113.10', 'Chrome/1', $at))->not->toBe($one)
        ->and(ClientFingerprint::hash('203.0.113.9', 'Firefox/1', $at))->not->toBe($one);
});

it('stops matching once the salt has rotated', function (): void {
    $at = Carbon::parse('2026-11-18 10:00:00');

    /*
     * The point of the rotation: last month's reports cannot be linked to
     * this month's, so a fingerprint ages out of usefulness on its own
     * rather than becoming a permanent pseudonym for a household.
     *
     * copy() because Carbon is mutable and addDays would otherwise move the
     * moment both sides of the comparison read.
     */
    expect(ClientFingerprint::hash('203.0.113.9', 'Chrome/1', $at->copy()->addDays(31)))
        ->not->toBe(ClientFingerprint::hash('203.0.113.9', 'Chrome/1', $at));
});

it('reveals nothing about the address it was made from', function (): void {
    $fingerprint = ClientFingerprint::hash('203.0.113.9', 'Chrome/1', Carbon::parse('2026-11-18 10:00:00'));

    expect($fingerprint)->toHaveLength(64)
        ->and($fingerprint)->not->toContain('203.0.113.9')
        // Salted, so the hash is not a lookup table anyone with a list of
        // addresses could invert.
        ->and($fingerprint)->not->toBe(hash('sha256', '203.0.113.9|Chrome/1'));
});
