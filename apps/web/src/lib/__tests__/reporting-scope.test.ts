import { describe, expect, it } from 'vitest';

import type { SavedWard } from '@/lib/account-wards';
import { interpretSubmission, type Reporting, wardBlock, whenAvailable } from '@/lib/report';

/*
 * The reporting scope, as the browser decides it (HW-E30-F02-T04;
 * 12 §12.4). The server decides for real — ReportingScopeTest is that half —
 * so what is pinned here is that the screen refuses the same things, before
 * anybody writes a word.
 */

const ANY: Reporting = { scope: 'any_ward', requires_saved_ward: false, saved_ward_cooldown_hours: 72 };
const SAVED_ONLY: Reporting = {
  scope: 'saved_wards_only',
  requires_saved_ward: true,
  saved_ward_cooldown_hours: 72,
};

function savedWard(overrides: Partial<SavedWard> = {}): SavedWard {
  return {
    id: 'a',
    ward_number: 4,
    slug_path: 'koshi/sunsari/koshara',
    local_level: { name: { ne: 'कोशारा', en: 'Koshara' }, type: 'sub_metropolitan_city' },
    relationship: 'permanent_address',
    is_primary: true,
    can_be_primary: true,
    open: true,
    saved_at: '2026-12-01T00:00:00+00:00',
    ...overrides,
  };
}

const WARD = { slugPath: 'koshi/sunsari/koshara', wardNumber: 4 };

describe('wardBlock', () => {
  it('blocks nothing while the rule is not known yet', () => {
    expect(wardBlock(WARD, [], null)).toBeNull();
  });

  it('blocks nothing under any_ward, saved or not', () => {
    expect(wardBlock(WARD, [], ANY)).toBeNull();
  });

  it('blocks a ward the citizen has not saved', () => {
    expect(wardBlock(WARD, [], SAVED_ONLY)).toEqual({ code: 'not-saved' });
  });

  it('does not take another ward in the same municipality for this one', () => {
    const elsewhere = savedWard({ ward_number: 5 });

    expect(wardBlock(WARD, [elsewhere], SAVED_ONLY)).toEqual({ code: 'not-saved' });
  });

  it('does not take the same ward number in another municipality for this one', () => {
    const elsewhere = savedWard({ slug_path: 'bagmati/kathmandu/sonapur' });

    expect(wardBlock(WARD, [elsewhere], SAVED_ONLY)).toEqual({ code: 'not-saved' });
  });

  it('blocks a ward still inside its cooldown, and says from when', () => {
    const saved = savedWard({ saved_at: '2026-12-01T00:00:00+00:00' });
    const block = wardBlock(WARD, [saved], SAVED_ONLY, new Date('2026-12-02T00:00:00Z'));

    expect(block?.code).toBe('in-cooldown');
    expect(block?.code === 'in-cooldown' && block.availableFrom.toISOString()).toBe(
      '2026-12-04T00:00:00.000Z',
    );
  });

  it('lets a ward through the moment its cooldown ends', () => {
    const saved = savedWard({ saved_at: '2026-12-01T00:00:00+00:00' });

    expect(wardBlock(WARD, [saved], SAVED_ONLY, new Date('2026-12-04T00:00:00Z'))).toBeNull();
  });

  it('treats a cooldown of zero as "saved is enough"', () => {
    const saved = savedWard({ saved_at: '2026-12-01T00:00:00+00:00' });
    const rule: Reporting = { ...SAVED_ONLY, saved_ward_cooldown_hours: 0 };

    expect(wardBlock(WARD, [saved], rule, new Date('2026-12-01T00:00:00Z'))).toBeNull();
  });

  it('measures the cooldown from the first time the ward was saved', () => {
    /*
     * One ward, two true relationships. The newer one must not restart a
     * cooldown the older one served — the same rule the gate applies on the
     * server, and the same reason: adding "I work here" to the ward you live
     * in buys no reach.
     */
    const rows = [
      savedWard({ id: 'new', relationship: 'workplace', saved_at: '2026-12-10T00:00:00+00:00' }),
      savedWard({ id: 'old', saved_at: '2026-12-01T00:00:00+00:00' }),
    ];

    expect(wardBlock(WARD, rows, SAVED_ONLY, new Date('2026-12-10T01:00:00Z'))).toBeNull();
  });
});

describe('whenAvailable', () => {
  it('gives a date and a time, in Devanagari digits for a Nepali reader', () => {
    const at = new Date(2026, 11, 18, 14, 30);

    expect(whenAvailable(at, 'en')).toBe('2026-12-18, 14:30');
    expect(whenAvailable(at, 'ne')).toBe('२०२६-१२-१८, १४:३०');
  });
});

describe('interpretSubmission, when the rule changed mid-draft', () => {
  it('reads a cooldown refusal, keeping the date the server sent', () => {
    const outcome = interpretSubmission(
      403,
      {
        type: '/problems/reporting-scope-restricted',
        detail: 'This ward was added to your account too recently.',
        reason: 'ward_in_cooldown',
        available_from: '2026-12-04T00:00:00+00:00',
      },
      'fallback',
    );

    expect(outcome).toEqual({
      kind: 'out-of-scope',
      reason: 'in-cooldown',
      availableFrom: '2026-12-04T00:00:00+00:00',
      message: 'This ward was added to your account too recently.',
    });
  });

  it('reads an unsaved-ward refusal, which has no date to wait for', () => {
    const outcome = interpretSubmission(
      403,
      {
        type: '/problems/reporting-scope-restricted',
        detail: 'Add this ward to My wards and try again.',
        reason: 'ward_not_saved',
      },
      'fallback',
    );

    expect(outcome.kind).toBe('out-of-scope');
    expect(outcome.kind === 'out-of-scope' && outcome.availableFrom).toBeNull();
  });

  it('does not mistake it for the unverified-email refusal, which is also a 403', () => {
    const outcome = interpretSubmission(
      403,
      { type: '/problems/email-not-verified', detail: 'Confirm your email address.' },
      'fallback',
    );

    expect(outcome.kind).toBe('not-verified');
  });
});
