import { describe, expect, it } from 'vitest';

import { effectOf, reasonProblem, shapeOf, valueLabel } from '@/lib/staff-settings';

/*
 * What the settings screen says (HW-E30-F02-T04; 12 §12.4).
 *
 * §12.4 requires the confirmation dialog to state the exact effect of a
 * change. These pin the sentences, because "are you sure?" over a setting
 * that turns a public feature off for a whole municipality is not a
 * confirmation of anything.
 */

describe('what a setting is', () => {
  it('knows the three settings the API sends', () => {
    expect(shapeOf('issues.submissions_paused')?.label).toBe('New reports');
    expect(shapeOf('issues.reporting_scope')?.label).toBe('Who can report');
    expect(shapeOf('issues.saved_ward_cooldown_hours')?.label).toBe('Saved-ward cooldown');
  });

  it('has nothing to say about a setting a newer API added', () => {
    expect(shapeOf('issues.something_new')).toBeNull();
  });
});

describe('what a value reads as', () => {
  it('names the two scopes in the words the screens use', () => {
    expect(valueLabel('issues.reporting_scope', 'any_ward')).toBe('Any ward');
    expect(valueLabel('issues.reporting_scope', 'saved_wards_only')).toBe('Saved wards only');
  });

  it('says open and paused, not true and false', () => {
    expect(valueLabel('issues.submissions_paused', false)).toBe('Open');
    expect(valueLabel('issues.submissions_paused', true)).toBe('Paused');
  });

  it('shows an unknown setting’s value rather than hiding it', () => {
    // More use to an operator than "unknown": the API is ahead of this build.
    expect(valueLabel('issues.something_new', 'ward_office')).toBe('ward_office');
  });
});

describe('the effect the dialog states', () => {
  it('says that narrowing the scope leaves reports already sent alone', () => {
    expect(effectOf('issues.reporting_scope', 'saved_wards_only')).toContain('not affected');
  });

  it('says that pausing leaves existing reports visible', () => {
    expect(effectOf('issues.submissions_paused', true)).toContain('stay visible');
  });

  it('distinguishes a zero cooldown from no cooldown rule at all', () => {
    expect(effectOf('issues.saved_ward_cooldown_hours', 0)).toContain('as soon as it is saved');
    expect(effectOf('issues.saved_ward_cooldown_hours', 24)).toContain('24 hours');
  });
});

describe('the reason', () => {
  it('refuses a reason too short to be one', () => {
    expect(reasonProblem('test')).not.toBeNull();
    expect(reasonProblem('   spam   ')).not.toBeNull();
  });

  it('accepts a sentence', () => {
    expect(reasonProblem('Brigading from outside the ward this week.')).toBeNull();
  });
});
