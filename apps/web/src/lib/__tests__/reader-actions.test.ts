import { describe, expect, it } from 'vitest';

import en from '../../../messages/en.json';
import ne from '../../../messages/ne.json';
import { confirmationsKey, confirmedCount, FLAG_REASONS, flagNeedsDetails } from '@/lib/reader-actions';
import { decisionLabel, reasonsFor, stateLabel } from '@/lib/moderation';

describe('flagging a report', () => {
  it('has a sentence for every reason in both languages', () => {
    for (const reason of FLAG_REASONS) {
      expect(en).toHaveProperty([`issue.flag.reason.${reason}`]);
      expect(ne).toHaveProperty([`issue.flag.reason.${reason}`]);
    }
  });

  it('asks for an explanation only of "other"', () => {
    expect(FLAG_REASONS.filter(flagNeedsDetails)).toEqual(['other']);
    expect(flagNeedsDetails(null)).toBe(false);
  });

  it('has a sentence for each limit the API names', () => {
    for (const what of ['flags', 'confirmations']) {
      for (const reason of ['connection_hourly', 'connection_daily']) {
        expect(en).toHaveProperty([`refusal.too-many-${what}.${reason}`]);
        expect(ne).toHaveProperty([`refusal.too-many-${what}.${reason}`]);
      }
    }
  });
});

describe('confirming a report', () => {
  it('reads the count and trusts nothing else', () => {
    expect(confirmedCount({ data: { confirmations_count: 4 } })).toBe(4);
    expect(confirmedCount({ data: { confirmations_count: '4' } })).toBeNull();
    expect(confirmedCount({ data: { confirmations_count: -1 } })).toBeNull();
    expect(confirmedCount(null)).toBeNull();
  });

  it('asks, rather than announcing nobody', () => {
    expect([0, 1, 2].map(confirmationsKey)).toEqual(['issue.confirm.none', 'issue.confirm.one', 'issue.confirm.many']);
  });
});

describe('a flag on the staff screens', () => {
  it('is never "published" by upholding it', () => {
    expect(decisionLabel('approve', 'content_flag')).toMatch(/take the report down/);
    expect(stateLabel('approved', 'content_flag')).toBe('Upheld');
    // Everything else keeps the words it had.
    expect(decisionLabel('approve', 'issue')).toBe('Publish');
    expect(decisionLabel('needs_review', 'content_flag')).toBe('Send back for review');
    expect(stateLabel('approved')).toBe('Published');
  });

  it('offers only the reasons that can be true of a flag', () => {
    expect(reasonsFor('content_flag')).toEqual(['spam', 'duplicate', 'other']);
    expect(reasonsFor('issue')).toContain('personal_data');
  });
});
