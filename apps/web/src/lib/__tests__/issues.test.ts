import { afterEach, describe, expect, it } from 'vitest';

import { isFiltered, isForeignLanguage, issueQuery, longDate, placeLine, readIssueFilters, relativeTime, reportedAt, statusLabel, statusTone, type IssueRow, type LifecycleStatus } from '@/lib/issues';

const STATUSES: LifecycleStatus[] = [
  'open',
  'community_confirmed',
  'reported_to_authority',
  'acknowledged',
  'in_progress',
  'resolved',
];

function row(overrides: Partial<IssueRow> = {}): IssueRow {
  return {
    public_id: '05f2-HENXT5H80Z',
    category: { key: 'drainage', label: { ne: 'ढल', en: 'Drainage' }, icon: 'waves' },
    title: 'Blocked drain beside the market',
    description: 'Standing water since the last rain.',
    language: 'en',
    lifecycle_status: 'open',
    confirmations_count: 0,
    provenance: 'community_report',
    location: { precision: 'approximate', latitude: null, longitude: null, text: null },
    submitted_at: '2026-12-01T09:00:00+00:00',
    published_at: '2026-12-03T09:00:00+00:00',
    ...overrides,
  };
}

describe('status badges', () => {
  it('has a word for every state the API can send', () => {
    const copy = Object.fromEntries(STATUSES.map((s) => [`issue.status.${s}`, `Label for ${s}`]));

    for (const status of STATUSES) {
      expect(statusLabel(status, copy)).toBe(`Label for ${status}`);
    }
  });

  it('falls back to the bare state rather than an empty badge', () => {
    // A state added to the API before the catalogue reads as its key, which is
    // ugly and true. An empty badge would be neither.
    expect(statusLabel('resolved', {})).toBe('resolved');
  });

  it('calls only a finished repair settled', () => {
    expect(statusTone('resolved')).toBe('done');

    for (const status of STATUSES.filter((s) => s !== 'resolved')) {
      // "In progress" beside an unrepaired drain must not read as good news.
      expect(statusTone(status)).toBe('working');
    }
  });
});

describe('filters', () => {
  it('reads what the form sends, empty choices included', () => {
    expect(readIssueFilters({ category: 'roads', status: 'open' })).toEqual({ category: 'roads', status: 'open' });
    expect(readIssueFilters({ category: '', status: 'resolved' })).toEqual({ status: 'resolved' });
    expect(isFiltered(readIssueFilters({ category: '', status: '' }))).toBe(false);
  });

  it('drops what cannot be a filter, so an edited link still shows the ward', () => {
    expect(readIssueFilters({ category: 'a&page=9', status: 'nonsense' })).toEqual({});
    expect(readIssueFilters({ category: ['roads', 'waste'], status: ['open'] })).toEqual({});
  });

  it('carries the filter from page to page, and says nothing when there is none', () => {
    expect(issueQuery({ category: 'roads', status: 'in_progress' }, 2)).toBe(
      '?category=roads&status=in_progress&page=2',
    );
    expect(issueQuery({ status: 'open' })).toBe('?status=open');
    expect(issueQuery({})).toBe('');
  });
});

describe('relative time', () => {
  const now = new Date('2026-12-15T12:00:00Z');

  it.each([
    ['2026-12-15T11:59:40Z', 'now', 'ne'],
    ['2026-12-15T11:30:00Z', '30 minutes ago', 'en'],
    ['2026-12-15T08:00:00Z', '4 hours ago', 'en'],
    ['2026-12-14T12:00:00Z', 'yesterday', 'en'],
    ['2026-12-11T12:00:00Z', '4 days ago', 'en'],
    ['2026-12-01T12:00:00Z', '2 weeks ago', 'en'],
    ['2026-09-15T12:00:00Z', '3 months ago', 'en'],
    ['2024-12-15T12:00:00Z', '2 years ago', 'en'],
  ])('reads %s as %s', (iso, expected, locale) => {
    const answer = relativeTime(iso, locale as 'ne' | 'en', now);

    // 'now' is checked loosely: Intl words it differently per locale, and the
    // assertion that matters is that under a minute never prints a number.
    if (expected === 'now') {
      expect(answer).not.toMatch(/\d|[०-९]/);
    } else {
      expect(answer).toBe(expected);
    }
  });

  it('writes Nepali in Devanagari numerals', () => {
    // The whole reason for using Intl rather than a table of our own.
    expect(relativeTime('2026-12-12T12:00:00Z', 'ne', now)).toBe('३ दिन पहिले');
  });
});

describe('which date a reader means', () => {
  it('dates a report from when it was reported, not when it was approved', () => {
    /*
     * A report that waited two days in the queue is two days old. Dating it
     * from publication would say "2 hours ago" and hide the wait — which is
     * the municipality's own conduct, and not this page's to flatter.
     */
    expect(reportedAt(row())).toBe('2026-12-01T09:00:00+00:00');
  });
});

describe('the place line', () => {
  it('shows what the reporter typed', () => {
    expect(placeLine(row({ location: { precision: 'approximate', latitude: null, longitude: null, text: 'By the school gate' } })))
      .toBe('By the school gate');
  });

  it('says nothing when there is nothing to say', () => {
    expect(placeLine(row())).toBeNull();
    expect(placeLine(row({ location: { precision: 'ward_only', latitude: null, longitude: null, text: '   ' } }))).toBeNull();
  });

  it('never turns a coordinate into a sentence', () => {
    /*
     * An approximate point is a 100 m grid square (FR-ISS-09). Printed as
     * numbers it reads as a doorstep, which is exactly the harm the rounding
     * exists to prevent. The map is v0.3.
     */
    const withPoint = row({
      location: { precision: 'approximate', latitude: 27.7, longitude: 85.3, text: null },
    });

    expect(placeLine(withPoint)).toBeNull();
  });
});

describe('language', () => {
  it('marks a report written in the other language', () => {
    expect(isForeignLanguage(row({ language: 'ne' }), 'en')).toBe(true);
    expect(isForeignLanguage(row({ language: 'en' }), 'en')).toBe(false);
  });
});

describe('relativeTime without Intl data for Nepali', () => {
  const supported = Intl.RelativeTimeFormat.supportedLocalesOf;

  afterEach(() => {
    Intl.RelativeTimeFormat.supportedLocalesOf = supported;
  });

  /**
   * `ne` is not in every ICU build. Node has it, which is why the tests above
   * exercise the Intl path; a browser with a reduced ICU resolves `ne` to
   * `en-US` and would otherwise print "8 minutes ago" on a Nepali page, next
   * to a ward number this project renders in Devanagari itself. That is what
   * the account screens showed, being the only client-rendered pages on the
   * public site.
   */
  function withoutNepali() {
    Intl.RelativeTimeFormat.supportedLocalesOf = ((locales: string | string[]) => {
      const asked = typeof locales === 'string' ? [locales] : locales;

      return asked.filter((tag) => !tag.startsWith('ne'));
    }) as typeof Intl.RelativeTimeFormat.supportedLocalesOf;
  }

  const now = new Date('2026-12-15T12:00:00Z');

  it('says it in Nepali anyway, with Devanagari digits', () => {
    withoutNepali();

    expect(relativeTime('2026-12-12T12:00:00Z', 'ne', now)).toBe('३ दिन पहिले');
    expect(relativeTime('2026-12-15T04:00:00Z', 'ne', now)).toBe('८ घण्टा पहिले');
    expect(relativeTime('2026-12-15T11:52:00Z', 'ne', now)).toBe('८ मिनेट पहिले');
    expect(relativeTime('2026-12-15T11:59:50Z', 'ne', now)).toBe('भर्खरै');
  });

  it('handles an instant in the future rather than printing a minus sign', () => {
    withoutNepali();

    expect(relativeTime('2026-12-18T12:00:00Z', 'ne', now)).toBe('३ दिनपछि');
  });

  it('leaves English alone', () => {
    withoutNepali();

    expect(relativeTime('2026-12-12T12:00:00Z', 'en', now)).toBe('3 days ago');
  });
});

describe('longDate', () => {
  /*
   * This engine has no `ne` data, so toLocaleDateString('ne-NP') answers in
   * English — which is how "December 29, 2026 मा पूरा हुन्छ।" reached the
   * account deletion screen, on the one line that tells somebody when their
   * account stops existing.
   */
  it('writes a Nepali date in Nepali, whatever Intl has', () => {
    expect(longDate('2026-12-29T04:00:00+00:00', 'ne')).toBe('२९ डिसेम्बर २०२६');
    expect(longDate('2027-01-01T00:00:00+00:00', 'ne')).toBe('१ जनवरी २०२७');
  });

  it('writes an English date the way the rest of the site does', () => {
    expect(longDate('2026-12-29T04:00:00+00:00', 'en')).toBe('29 December 2026');
  });

  it('says nothing rather than "Invalid Date" when the API sends something odd', () => {
    expect(longDate('not-a-date', 'ne')).toBe('');
  });
});
