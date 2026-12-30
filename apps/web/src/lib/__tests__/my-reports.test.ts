import { describe, expect, it } from 'vitest';

import {
  appealStage,
  groupByPlace,
  moderationLabel,
  publicPath,
  readMyReports,
  refusalReason,
  reportStage,
  type MyReport,
  type ModerationState,
} from '@/lib/my-reports';

/*
| My reports, the parts that are decisions rather than markup
| (HW-E30-F03-T02). The screens themselves are driven by the API and checked
| in the browser; what is worth a test here is the grouping, the three stages,
| and the rule that a refusal always has something to say.
*/

function report(overrides: Partial<MyReport> = {}): MyReport {
  return {
    public_id: '05f2-HENXT5H80Z',
    title: 'Blocked drain by the school',
    language: 'en',
    moderation_state: 'pending',
    lifecycle_status: 'open',
    published: false,
    ward: { number: 4, slug_path: 'bagmati/kathmandu/himtara' },
    local_level: { name: { ne: 'हिमतारा', en: 'Himtara' }, type: 'municipality' },
    submitted_at: '2026-12-10T08:00:00Z',
    updated_at: '2026-12-10T08:00:00Z',
    ...overrides,
  };
}

describe('readMyReports', () => {
  it('reads a page, and survives a body that is not one', () => {
    expect(readMyReports({ data: [report()], meta: { total: 7, page: 2, per_page: 25 } })).toMatchObject({
      total: 7,
      page: 2,
      perPage: 25,
    });

    // A 500 with an HTML body, or a dropped connection: an empty list beats a
    // thrown error on a screen whose job is to reassure.
    expect(readMyReports(null)).toEqual({ reports: [], total: 0, page: 1, perPage: 25 });
    expect(readMyReports({ data: 'nonsense' }).reports).toEqual([]);
  });
});

describe('groupByPlace', () => {
  it('groups by municipality and keeps the order the API sent', () => {
    const groups = groupByPlace(
      [
        report({ public_id: 'a', ward: { number: 4, slug_path: 'p/d/alpha' } }),
        report({ public_id: 'b', ward: { number: 1, slug_path: 'p/d/beta' } }),
        report({ public_id: 'c', ward: { number: 9, slug_path: 'p/d/alpha' } }),
      ],
      'en',
      'Municipality not named',
    );

    // Two groups, not three: a second report in the same municipality joins
    // the first group even though a report from elsewhere came in between.
    expect(groups).toHaveLength(2);
    expect(groups[0]?.slugPath).toBe('p/d/alpha');
    expect(groups[0]?.reports.map((r) => r.public_id)).toEqual(['a', 'c']);
    expect(groups[1]?.reports.map((r) => r.public_id)).toEqual(['b']);
  });

  it('names the municipality in the reader\'s language, and falls back when it has no name', () => {
    const [nepali] = groupByPlace([report()], 'ne', 'Municipality not named');
    expect(nepali?.localLevel).toBe('हिमतारा');

    const [unnamed] = groupByPlace(
      [report({ local_level: { name: { ne: null, en: null }, type: null } })],
      'en',
      'Municipality not named',
    );
    expect(unnamed?.localLevel).toBe('Municipality not named');
  });

  it('gives a group a key even when the report has no path', () => {
    // A report whose ward is missing from the response still has to render,
    // and React still needs a key that does not collide.
    const groups = groupByPlace(
      [report({ ward: { number: null, slug_path: null } })],
      'en',
      'Municipality not named',
    );

    expect(groups[0]?.key).toBe('unknown-0');
    expect(groups[0]?.slugPath).toBeNull();
  });

  it('groups nothing into nothing', () => {
    expect(groupByPlace([], 'en', 'Municipality not named')).toEqual([]);
  });
});

describe('reportStage', () => {
  it('reads published from the API, never from the state name', () => {
    // The API answers `published`; a state added later must not start
    // linking to a public page on its own.
    expect(reportStage({ moderation_state: 'approved', published: true })).toBe('published');
    expect(reportStage({ moderation_state: 'approved', published: false })).toBe('refused');
  });

  it.each<[ModerationState, 'waiting' | 'refused']>([
    ['pending', 'waiting'],
    ['needs_review', 'waiting'],
    ['flagged', 'waiting'],
    ['rejected', 'refused'],
    ['archived', 'refused'],
  ])('puts %s with the %s reports', (state, stage) => {
    expect(reportStage({ moderation_state: state, published: false })).toBe(stage);
  });
});

describe('moderationLabel', () => {
  const copy = {
    'reports.state.pending': 'Waiting for review',
    'reports.state.rejected': 'Not published',
    'reports.state.archived': 'No longer shown',
  };

  it('tells a reporter the queue is still working, not that they were flagged', () => {
    // needs_review and flagged are the queue's words for why a decision is
    // slow. To the person who reported it they mean the same as pending.
    for (const state of ['pending', 'needs_review', 'flagged'] as ModerationState[]) {
      expect(moderationLabel(state, copy)).toBe('Waiting for review');
    }

    expect(moderationLabel('rejected', copy)).toBe('Not published');
    expect(moderationLabel('archived', copy)).toBe('No longer shown');
  });

  it('falls back to the state itself rather than printing undefined', () => {
    expect(moderationLabel('rejected', {})).toBe('rejected');
  });
});

describe('refusalReason', () => {
  const copy = {
    'reports.refusal.duplicate': 'The same problem had already been reported.',
    'reports.refusal.unstated': 'A moderator refused it and did not record a reason.',
  };

  it('says why, from the code', () => {
    expect(refusalReason({ state: 'rejected', reason: 'duplicate', at: null }, copy))
      .toBe('The same problem had already been reported.');
  });

  it('always has something to say', () => {
    // A refusal recorded before reasons were required, and a code this build
    // has no copy for, both land on the same honest sentence. Saying nothing
    // would be worse; inventing a reason would be worse still.
    expect(refusalReason({ state: 'rejected', reason: null, at: null }, copy))
      .toBe('A moderator refused it and did not record a reason.');
    expect(refusalReason({ state: 'rejected', reason: 'invented_later', at: null }, copy))
      .toBe('A moderator refused it and did not record a reason.');
  });

  it('says nothing at all when there was no refusal', () => {
    expect(refusalReason(null, copy)).toBe('');
  });
});

describe('publicPath', () => {
  it('links only where there is a public page', () => {
    expect(publicPath({ published: true, public_id: '05f2-HENXT5H80Z' }, 'ne'))
      .toBe('/ne/issue/05f2-HENXT5H80Z');
    expect(publicPath({ published: false, public_id: '05f2-HENXT5H80Z' }, 'ne')).toBeNull();
  });
});

describe('appealStage', () => {
  const appeal = { message: 'It is on public land.', submitted_at: '2026-12-30T10:00:00Z' };

  it('says nothing when nobody appealed, or when the appeal worked', () => {
    expect(appealStage({ moderation_state: 'rejected', published: false, appeal: null })).toBeNull();
    expect(appealStage({ moderation_state: 'approved', published: true, appeal })).toBeNull();
  });

  it('tells waiting from refused again', () => {
    expect(appealStage({ moderation_state: 'needs_review', published: false, appeal })).toBe('waiting');
    expect(appealStage({ moderation_state: 'rejected', published: false, appeal })).toBe('refused');
  });
});
