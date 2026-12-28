import { describe, expect, it } from 'vitest';

import {
  type Draft,
  EMPTY_DRAFT,
  fill,
  furthestStep,
  interpretSubmission,
  type Limits,
  named,
  problemMessage,
  problems,
  remaining,
  stepComplete,
  submitBody,
  wardLabel,
} from '@/lib/report';

/** The bounds the API sends, which are the database's CHECK constraints. */
const limits: Limits = {
  title_min: 5,
  title_max: 120,
  description_min: 10,
  description_max: 2000,
  location_text_max: 200,
};

const ward = {
  slugPath: 'koshi/sunsari/koshara',
  wardNumber: 4,
  localLevelName: { ne: 'कोशरा नगरपालिका', en: 'Koshara Nagarpalika' },
};

/** A draft that would be accepted, to spoil one field at a time. */
const good: Draft = {
  ...EMPTY_DRAFT,
  ward,
  category: 'drainage',
  title: 'Blocked drain by the school',
  description: 'The drain has overflowed onto the road since Tuesday and children walk through it.',
  language: 'en',
};

describe('the sequence', () => {
  it('will not let a step be left before it is done', () => {
    expect(stepComplete('ward', EMPTY_DRAFT, limits)).toBe(false);
    expect(stepComplete('ward', { ...EMPTY_DRAFT, ward }, limits)).toBe(true);
    expect(stepComplete('category', { ...EMPTY_DRAFT, ward }, limits)).toBe(false);
    expect(stepComplete('details', { ...good, description: '' }, limits)).toBe(false);
    expect(stepComplete('review', good, limits)).toBe(true);
  });

  it('reports the furthest step the draft has earned, never one beyond it', () => {
    expect(furthestStep(EMPTY_DRAFT, limits)).toBe('ward');
    expect(furthestStep({ ...EMPTY_DRAFT, ward }, limits)).toBe('category');
    expect(furthestStep({ ...EMPTY_DRAFT, ward, category: 'roads' }, limits)).toBe('details');
    expect(furthestStep(good, limits)).toBe('review');
  });

  it('falls back to the first unfinished step when a later one is undone', () => {
    // Clearing the category must not leave the flow sitting on review.
    expect(furthestStep({ ...good, category: null }, limits)).toBe('category');
  });
});

describe('problems', () => {
  it('says nothing about a field nobody has typed in yet, beyond that it is needed', () => {
    const codes = problems(EMPTY_DRAFT, limits).map((problem) => problem.code);

    // Not "too short": an empty field is not yet wrong, it is unfilled.
    expect(codes).toEqual(['required']);
    expect(codes).not.toContain('titleShort');
  });

  it('is specific about what is wrong, with the server’s own numbers', () => {
    const short = problems({ ...good, description: 'Too short' }, limits);

    expect(short).toEqual([{ field: 'description', code: 'descriptionShort', values: { min: 10 } }]);
    expect(
      problemMessage(short[0], { 'problem.descriptionShort': 'Add a few more words to the description (at least {min} characters).' }),
    ).toBe('Add a few more words to the description (at least 10 characters).');
  });

  it('catches a title that is too short and one that is too long', () => {
    expect(problems({ ...good, title: 'Drn' }, limits).map((p) => p.code)).toEqual(['titleShort']);
    expect(problems({ ...good, title: 'x'.repeat(121) }, limits).map((p) => p.code)).toEqual(['titleLong']);
    expect(problems({ ...good, title: 'x'.repeat(120) }, limits)).toEqual([]);
  });

  it('measures the trimmed value, so spaces cannot pass for words', () => {
    expect(problems({ ...good, title: `  ${'ab'}  ` }, limits).map((p) => p.code)).toEqual(['titleShort']);
    expect(problems({ ...good, description: '          ' }, limits).map((p) => p.code)).toEqual(['required']);
  });

  it('checks a described place against its own limit', () => {
    const long: Draft = { ...good, location: { kind: 'described', text: 'x'.repeat(201) } };

    expect(problems(long, limits).map((p) => p.code)).toEqual(['placeLong']);
  });

  it('counts down as the spec’s live counters do', () => {
    expect(remaining('', 120)).toBe(120);
    expect(remaining('  abc  ', 120)).toBe(117);
  });
});

describe('submitBody', () => {
  it('sends only what was filled in', () => {
    expect(submitBody(good, null)).toEqual({
      category_key: 'drainage',
      title: 'Blocked drain by the school',
      description: 'The drain has overflowed onto the road since Tuesday and children walk through it.',
      language: 'en',
    });
  });

  /*
   * The ids of the photographs that arrived, and nothing about the ones that
   * did not (HW-E12). Naming an id the server cannot attach refuses the whole
   * report, which is a heavy price for a picture the person could simply drop.
   */
  it('names the photographs that arrived, and leaves out the ones that did not', () => {
    const body = submitBody(
      {
        ...good,
        photos: [
          { key: 'a', name: 'a.jpg', preview: 'blob:a', status: 'ready', mediaId: 'id-a', error: null },
          { key: 'b', name: 'b.jpg', preview: 'blob:b', status: 'uploading', mediaId: null, error: null },
          { key: 'c', name: 'c.jpg', preview: 'blob:c', status: 'failed', mediaId: null, error: 'Too large' },
        ],
      },
      null,
    );

    expect(body.media_ids).toEqual(['id-a']);
  });

  it('sends no media_ids at all when no photograph was chosen', () => {
    expect(submitBody(good, null)).not.toHaveProperty('media_ids');
  });

  it('trims, and leaves an empty place description out rather than sending ""', () => {
    const body = submitBody({ ...good, title: '  Blocked drain  ', location: { kind: 'described', text: '   ' } }, null);

    expect(body.title).toBe('Blocked drain');
    expect(body).not.toHaveProperty('location_text');
  });

  it('never publishes an exact spot unless it was asked for', () => {
    const at = { kind: 'coordinates' as const, latitude: 26.66, longitude: 87.28 };

    // The default is approximate: having a coordinate is not consent to
    // publish it (09 §5.5).
    expect(submitBody({ ...good, location: { ...at, precise: false } }, null).location_public_precision).toBe('approximate');
    expect(submitBody({ ...good, location: { ...at, precise: true } }, null).location_public_precision).toBe('precise');
  });

  it('includes a Turnstile token only when there is one', () => {
    expect(submitBody(good, 'token')).toHaveProperty('turnstile_token', 'token');
    expect(submitBody(good, '')).not.toHaveProperty('turnstile_token');
  });
});

describe('interpretSubmission', () => {
  const fallback = 'The report could not be sent.';

  it('reads a receipt', () => {
    const receipt = {
      public_id: '5f3a-7K2MQ9XW4R',
      moderation_state: 'pending',
      lifecycle_status: 'reported',
      submitted_at: '2026-12-15T10:00:00+00:00',
      review_hours: 24,
      ward_number: 4,
    };

    expect(interpretSubmission(201, { data: receipt }, fallback)).toEqual({ kind: 'sent', receipt });
  });

  it('tells the four refusals apart, because each needs a different screen', () => {
    expect(
      interpretSubmission(503, { type: '/problems/submissions-paused', detail: 'New reports are paused for now.' }, fallback),
    ).toEqual({ kind: 'paused' });

    expect(interpretSubmission(403, { type: '/problems/email-not-verified', detail: 'Verify your address.' }, fallback)).toEqual({
      kind: 'not-verified',
    });

    expect(
      interpretSubmission(429, { type: '/problems/too-many-reports', detail: 'Too many reports.', retry_after: 900 }, fallback),
      // toMatchObject: the outcome also carries the Refusal the screen
      // renders its sentence from. That is its own test, below.
    ).toMatchObject({ kind: 'throttled', retryAfterSeconds: 900, message: 'Too many reports.' });

    expect(interpretSubmission(401, {}, fallback)).toEqual({ kind: 'signed-out' });
  });

  it('puts a validation error beside its field', () => {
    // toMatchObject, not toEqual: an invalid outcome also carries the machine-
    // readable rules (HW-E15-F03-T02), which the next test is about.
    expect(
      interpretSubmission(
        422,
        { message: 'The given data was invalid.', errors: { title: ['The title must be at least 5 characters.'] } },
        fallback,
      ),
    ).toMatchObject({
      kind: 'invalid',
      errors: { title: 'The title must be at least 5 characters.' },
      message: 'The given data was invalid.',
    });
  });

  it('carries the rules a field failed, so the browser can say it in Nepali', () => {
    const outcome = interpretSubmission(
      422,
      {
        message: 'The given data was invalid.',
        errors: { title: ['The title must be at least 5 characters.'] },
        rules: { title: [{ rule: 'min', parameters: ['5'], type: 'string' }] },
      },
      fallback,
    );

    expect(outcome).toMatchObject({
      kind: 'invalid',
      rules: { title: [{ rule: 'min', parameters: ['5'], type: 'string' }] },
    });
  });

  it('still reads a 422 from an API that sends no rules', () => {
    // The member was added without taking anything away, so a response from
    // before it existed still puts the English beside the field.
    const outcome = interpretSubmission(422, { message: 'Invalid.', errors: { title: ['Too short.'] } }, fallback);

    expect(outcome).toMatchObject({ kind: 'invalid', errors: { title: 'Too short.' }, rules: {} });
  });

  it('has something to say when the answer is not a problem document', () => {
    expect(interpretSubmission(500, null, fallback)).toMatchObject({ kind: 'refused', message: fallback });
    expect(interpretSubmission(429, { detail: '   ' }, fallback)).toMatchObject({
      kind: 'throttled',
      retryAfterSeconds: 3600,
      message: fallback,
    });
  });
});

describe('words', () => {
  it('falls back to the other script rather than to nothing', () => {
    expect(named({ ne: 'कोशरा', en: 'Koshara' }, 'ne')).toBe('कोशरा');
    expect(named({ ne: null, en: 'Koshara' }, 'ne')).toBe('Koshara');
    expect(named({ ne: null, en: null }, 'en')).toBe('');
  });

  it('labels a saved ward with its relationship and a picked one without', () => {
    // The relationship labels keep the account screens' own key names:
    // one translation, read from two places.
    const copy = { wardNumber: 'Ward {number}', 'wards.relationship.permanent_address': 'Permanent address' };

    expect(wardLabel({ ...ward, relationship: 'permanent_address' }, 'en', copy)).toBe(
      'Permanent address · Ward 4, Koshara Nagarpalika',
    );
    expect(wardLabel(ward, 'en', copy)).toBe('Ward 4, Koshara Nagarpalika');
  });

  it('writes the ward number in the script the reader is reading', () => {
    // It said "वडा 4" in the middle of a Nepali sentence until it did.
    const copy = { wardNumber: 'वडा {number}' };

    expect(wardLabel(ward, 'ne', copy)).toBe('वडा ४, कोशरा नगरपालिका');
  });

  it('fills a template', () => {
    expect(fill('at least {min} characters', { min: 10 })).toBe('at least 10 characters');
    expect(fill('nothing to fill', { min: 10 })).toBe('nothing to fill');
  });
});
