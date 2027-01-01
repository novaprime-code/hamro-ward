import { describe, expect, it } from 'vitest';

import {
  type Authority,
  blockedReason,
  decisionLabel,
  humanMinutes,
  needsNote,
  needsReason,
  queueQuery,
  reasonLabel,
  REASON_CODES,
  refusalMessage,
  replyLabel,
  stateLabel,
  waitingLabel,
} from '@/lib/moderation';

/** An authority answer with nothing standing in the way, to vary one field at a time. */
const clear: Authority = {
  has_declared: true,
  recused: false,
  may_decide: true,
  needs_confirmation: false,
  needs_confirmation_because: null,
  awaiting_confirmation: false,
  proposed: null,
  proposed_by_me: false,
  may_confirm: false,
};

describe('words', () => {
  it('names states and decisions in the moderator’s terms, not the schema’s', () => {
    expect(stateLabel('pending')).toBe('Waiting for review');
    expect(stateLabel('approved')).toBe('Published');
    expect(decisionLabel('approve')).toBe('Publish');
    expect(decisionLabel('request_second_approval')).toBe('Propose, for a colleague to confirm');
  });

  it('has a label for every reason code the API accepts', () => {
    for (const code of REASON_CODES) {
      expect(reasonLabel(code)).not.toBe(code);
    }

    expect(REASON_CODES).toContain('accuses_named_person');
    expect(REASON_CODES).toContain('other');
  });
});

describe('what a decision needs', () => {
  it('asks for a reason exactly where the server insists on one', () => {
    expect(needsReason('reject')).toBe(true);
    expect(needsReason('flag')).toBe(true);
    expect(needsReason('decline_confirmation')).toBe(true);
    expect(needsReason('approve')).toBe(false);
    expect(needsReason('archive')).toBe(false);
    expect(needsReason('confirm')).toBe(false);
  });

  it('asks a proposal for a reason only when it proposes a refusal', () => {
    expect(needsReason('request_second_approval', 'reject')).toBe(true);
    expect(needsReason('request_second_approval', 'approve')).toBe(false);
    expect(needsReason('request_second_approval', null)).toBe(false);
  });

  it('makes “other” explain itself', () => {
    expect(needsNote('other')).toBe(true);
    expect(needsNote('spam')).toBe(false);
    expect(needsNote(null)).toBe(false);
  });
});

describe('durations', () => {
  it('coarsens as the wait grows', () => {
    expect(humanMinutes(0)).toBe('0 min');
    expect(humanMinutes(59)).toBe('59 min');
    expect(humanMinutes(60)).toBe('1 hour');
    expect(humanMinutes(150)).toBe('2 hours');
    expect(humanMinutes(60 * 47)).toBe('47 hours');
    expect(humanMinutes(60 * 48)).toBe('2 days');
    expect(humanMinutes(60 * 24 * 9)).toBe('9 days');
  });

  it('never reports a negative age', () => {
    expect(humanMinutes(-5)).toBe('0 min');
  });

  it('says how long an item waited, and adds the overrun only when late', () => {
    expect(waitingLabel({ waiting_minutes: 90, overdue: false, overdue_minutes: null })).toBe('Waiting 1 hour');
    expect(waitingLabel({ waiting_minutes: 60 * 50, overdue: true, overdue_minutes: 120 })).toBe(
      'Waiting 2 days — 2 hours past the target',
    );
    // Flagged overdue but with no figure: say what is known, invent nothing.
    expect(waitingLabel({ waiting_minutes: 30, overdue: true, overdue_minutes: null })).toBe('Waiting 30 min');
  });
});

describe('blockedReason', () => {
  it('says nothing when the moderator may simply decide', () => {
    expect(blockedReason(clear)).toBeNull();
  });

  it('sends an undeclared moderator to declare first', () => {
    expect(blockedReason({ ...clear, has_declared: false, may_decide: false })).toMatch(/Declare whether you have/);
  });

  it('puts a recusal ahead of everything else', () => {
    const recused = { ...clear, recused: true, may_decide: false, needs_confirmation: true };

    expect(blockedReason(recused)).toMatch(/recusal covering this item/);
  });

  it('distinguishes my own proposal from a colleague’s', () => {
    const mine = { ...clear, awaiting_confirmation: true, proposed: 'approve' as const, proposed_by_me: true };
    const theirs = { ...clear, awaiting_confirmation: true, proposed: 'approve' as const, proposed_by_me: false };

    expect(blockedReason(mine)).toMatch(/You have proposed a decision/);
    expect(blockedReason(theirs)).toMatch(/different affiliation or none/);
    // A colleague's proposal that I am entitled to confirm is not a blockage at all.
    expect(blockedReason({ ...theirs, may_confirm: true })).toBeNull();
  });

  it('explains a required confirmation in the server’s own words', () => {
    const restricted = {
      ...clear,
      needs_confirmation: true,
      needs_confirmation_because: 'this item is marked as restricted',
      may_decide: false,
    };

    expect(blockedReason(restricted)).toBe(
      'You cannot settle this on your own — this item is marked as restricted. Propose it instead, and a colleague will confirm.',
    );
  });
});

describe('queueQuery', () => {
  it('leaves out everything that is not set', () => {
    expect(queueQuery({})).toBe('');
    expect(queueQuery({ assignment: 'any', page: 1, overdue: false })).toBe('');
  });

  it('repeats the state parameter so Laravel reads an array', () => {
    expect(queueQuery({ state: ['pending', 'flagged'] })).toBe('?state%5B%5D=pending&state%5B%5D=flagged');
  });

  it('sends ward zero rather than dropping it', () => {
    // Ward 0 is not a real ward, but `if (ward)` would silently discard it and
    // show the whole municipality instead of an empty list — the wrong answer.
    expect(queueQuery({ ward: 0 })).toBe('?ward=0');
    expect(queueQuery({ ward: null })).toBe('');
  });

  it('keeps an explicit “not restricted” filter, which is not the same as no filter', () => {
    expect(queueQuery({ restricted: false })).toBe('?restricted=0');
    expect(queueQuery({ restricted: true })).toBe('?restricted=1');
  });

  it('names a queue when one tab is chosen, and none when it is not', () => {
    // Undefined is "everything", which is the default: a municipality is two
    // people, and a queue each is how one of them goes unread.
    expect(queueQuery({ queue: 'corrections' })).toBe('?queue=corrections');
    expect(queueQuery({ queue: undefined })).toBe('');
  });

  it('builds a whole filter set', () => {
    expect(
      queueQuery({ queue: 'corrections', state: ['pending'], ward: 4, assignment: 'me', overdue: true, page: 3 }),
    ).toBe('?queue=corrections&state%5B%5D=pending&ward=4&assignment=me&overdue=1&page=3');
  });
});

describe('queueQuery with a velocity filter present', () => {
  it('does not invent a parameter for alerts, which are not filtered', () => {
    // An alert about ward 4 is still true while somebody is looking at ward
    // 9, so it rides along in the queue's meta rather than being filtered
    // with the list.
    expect(queueQuery({ ward: 9 })).toBe('?ward=9');
  });
});

describe('refusalMessage', () => {
  it('prefers the problem document’s own sentence', () => {
    expect(
      refusalMessage(409, {
        type: '/problems/moderation-refused',
        title: 'Moderation refused',
        detail: 'A moderator of a different affiliation has to confirm this.',
      }),
    ).toBe('A moderator of a different affiliation has to confirm this.');
  });

  it('falls back through message and title', () => {
    expect(refusalMessage(403, { message: 'Your role here does not allow that.' })).toBe('Your role here does not allow that.');
    expect(refusalMessage(409, { title: 'Conflict' })).toBe('Conflict');
    expect(refusalMessage(409, { detail: '   ' , title: 'Conflict' })).toBe('Conflict');
  });

  it('has something to say when the answer is not a problem document', () => {
    expect(refusalMessage(404, null)).toBe('That item is not in this municipality.');
    expect(refusalMessage(403, undefined)).toBe('Your role here does not allow that.');
    expect(refusalMessage(500, '<html>502 Bad Gateway</html>')).toBe('Something went wrong. Try again in a moment.');
  });
});

describe('a correction', () => {
  it('is accepted, not published', () => {
    expect(stateLabel('approved', 'correction')).toBe('Accepted');
    expect(decisionLabel('approve', 'correction')).toBe('Accept the correction');
    expect(decisionLabel('needs_review', 'correction')).toBe(decisionLabel('needs_review'));
    expect(stateLabel('approved', 'issue')).toBe('Published');
  });

  it('says whether its sender can be told, or was', () => {
    const nobody = { reply_sent_at: null, from_account: false, has_contact: false };

    expect(replyLabel(nobody)).toBe('No address was left');
    expect(replyLabel({ ...nobody, has_contact: true })).toBe('Sent by email once you decide');
    expect(replyLabel({ ...nobody, from_account: true })).toBe('Sent by email once you decide');
    expect(replyLabel({ ...nobody, reply_sent_at: '2026-12-30T10:00:00Z' })).toMatch(/^Sent 30\/12\/2026/);
  });
});
