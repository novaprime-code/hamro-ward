import { describe, expect, it } from 'vitest';

import en from '../../../messages/en.json';
import ne from '../../../messages/ne.json';
import { type FieldRule, fieldSentence, fieldSentences, readFieldRules, validationKey } from '../validation';

const copy = ne as unknown as Record<string, string>;
const english = en as unknown as Record<string, string>;

function body(rules: unknown): unknown {
  return { message: 'The given data was invalid.', errors: {}, rules };
}

describe('readFieldRules', () => {
  it('reads the rules a 422 carries', () => {
    expect(readFieldRules(body({ title: [{ rule: 'min', parameters: ['10'], type: 'string' }] }))).toEqual({
      title: [{ rule: 'min', parameters: ['10'], type: 'string' }],
    });
  });

  it('is empty for a body with no rules, so an older API still renders', () => {
    expect(readFieldRules({ message: 'x', errors: { title: ['too short'] } })).toEqual({});
    expect(readFieldRules(null)).toEqual({});
    expect(readFieldRules('not an object')).toEqual({});
  });

  it('drops entries that are not shaped like a rule', () => {
    // This is a response body, and a rule name becomes a lookup key.
    const out = readFieldRules(body({ title: [{ parameters: ['10'] }, 'nonsense', null, { rule: '' }] }));

    expect(out).toEqual({});
  });

  it('keeps only string parameters', () => {
    const out = readFieldRules(body({ title: [{ rule: 'min', parameters: ['10', 5, null] }] }));

    expect(out.title?.[0]?.parameters).toEqual(['10']);
  });
});

describe('validationKey', () => {
  it('keys a size rule on what it measures', () => {
    expect(validationKey({ rule: 'min', parameters: ['10'], type: 'string' })).toBe('validation.min.string');
    expect(validationKey({ rule: 'min', parameters: ['10'], type: 'numeric' })).toBe('validation.min.numeric');
  });

  it('falls back to a string measure when the API sent no type', () => {
    expect(validationKey({ rule: 'max', parameters: ['10'] })).toBe('validation.max.string');
  });

  it('keys a plain rule on its name', () => {
    expect(validationKey({ rule: 'required', parameters: [] })).toBe('validation.required');
  });

  it('refuses a rule this build does not know', () => {
    // No key, so no lookup on a string that arrived over the wire.
    expect(validationKey({ rule: 'not_a_rule', parameters: [] })).toBeNull();
    expect(validationKey({ rule: '__proto__', parameters: [] })).toBeNull();
  });
});

describe('fieldSentence', () => {
  const min: FieldRule[] = [{ rule: 'min', parameters: ['10'], type: 'string' }];

  it('answers a Nepali reader in Nepali, with the label the form shows', () => {
    const sentence = fieldSentence(min, 'The title must be at least 10 characters.', 'शीर्षक', copy, 'ne');

    expect(sentence).toBe('शीर्षक कम्तीमा १० अक्षरको हुनुपर्छ।');
    expect(sentence).not.toMatch(/[A-Za-z]/);
  });

  it('writes the number in Devanagari digits, as every other number is', () => {
    expect(fieldSentence(min, 'x', 'शीर्षक', copy, 'ne')).toContain('१०');
  });

  it('writes an English sentence for an English reader', () => {
    expect(fieldSentence(min, 'x', 'Title', english, 'en')).toBe('Title must be at least 10 characters.');
  });

  it("falls back to the API's English when the form gave no label", () => {
    // Without a label the sentence would name a field as the empty string.
    expect(fieldSentence(min, 'The title must be at least 10 characters.', undefined, copy, 'ne')).toBe(
      'The title must be at least 10 characters.',
    );
  });

  it("falls back to the API's English for a rule with no copy", () => {
    const exotic: FieldRule[] = [{ rule: 'not_a_rule', parameters: [] }];

    expect(fieldSentence(exotic, 'Something specific is wrong.', 'शीर्षक', copy, 'ne')).toBe(
      'Something specific is wrong.',
    );
  });

  it('falls back when the catalogue holds the key but not the translation', () => {
    // The state a half-finished locale is in.
    expect(fieldSentence(min, 'The English.', 'शीर्षक', { 'validation.min.string': '   ' }, 'ne')).toBe('The English.');
  });

  it('names both bounds of a between rule', () => {
    const between: FieldRule[] = [{ rule: 'between', parameters: ['1', '32'], type: 'numeric' }];

    expect(fieldSentence(between, 'x', 'वडा', copy, 'ne')).toBe('वडा १ देखि ३२ बीचको हुनुपर्छ।');
  });

  it('lists the permitted values of an in rule', () => {
    const inRule: FieldRule[] = [{ rule: 'in', parameters: ['ward', 'local_level'] }];

    expect(fieldSentence(inRule, 'x', 'क्षेत्र', copy, 'ne')).toContain('ward, local_level');
  });

  it('shows one sentence for a field that failed several rules', () => {
    // An input can show one message, and the first is the one Laravel's own
    // English would have shown.
    const several: FieldRule[] = [
      { rule: 'email', parameters: [] },
      { rule: 'min', parameters: ['20'], type: 'string' },
    ];

    expect(fieldSentence(several, 'x', 'इमेल', copy, 'ne')).toBe(
      'इमेल पूरा इमेल ठेगाना हुनुपर्छ, जस्तै name@example.com।',
    );
  });

  it('leaves a non-numeric parameter as it was given', () => {
    const size: FieldRule[] = [{ rule: 'size', parameters: ['abc'], type: 'string' }];

    expect(fieldSentence(size, 'x', 'कोड', copy, 'ne')).toContain('abc');
  });
});

describe('fieldSentences', () => {
  it('translates every field a 422 rejected', () => {
    const out = fieldSentences(
      {
        title: [{ rule: 'min', parameters: ['10'], type: 'string' }],
        description: [{ rule: 'required', parameters: [] }],
      },
      { title: 'The title is too short.', description: 'The description field is required.' },
      { title: 'शीर्षक', description: 'विवरण' },
      copy,
      'ne',
    );

    expect(out).toEqual({
      title: 'शीर्षक कम्तीमा १० अक्षरको हुनुपर्छ।',
      description: 'विवरण चाहिन्छ।',
    });
  });

  it('lets one field fall back without dragging the others into English', () => {
    const out = fieldSentences(
      {
        title: [{ rule: 'min', parameters: ['10'], type: 'string' }],
        turnstile_token: [{ rule: 'not_a_rule', parameters: [] }],
      },
      { title: 'too short', turnstile_token: 'The challenge failed. Try again.' },
      { title: 'शीर्षक' },
      copy,
      'ne',
    );

    expect(out.title).toBe('शीर्षक कम्तीमा १० अक्षरको हुनुपर्छ।');
    expect(out.turnstile_token).toBe('The challenge failed. Try again.');
  });

  it('keeps a field the API reported with no rule for it', () => {
    // A field whose English arrived but whose rule did not is still shown.
    const out = fieldSentences({}, { email: 'That address is already in use.' }, { email: 'इमेल' }, copy, 'ne');

    expect(out.email).toBe('That address is already in use.');
  });
});

describe('the catalogues', () => {
  const keys = Object.keys(ne as Record<string, string>).filter((key) => key.startsWith('validation.'));

  it('has validation copy in both languages', () => {
    expect(keys.length).toBeGreaterThan(20);

    for (const key of keys) {
      expect(english[key], key).toBeDefined();
    }
  });

  it('uses the same placeholders in both languages', () => {
    // A placeholder that exists in one language and not the other is a
    // sentence with a hole in it for half the readers.
    for (const key of keys) {
      const nePlaceholders = [...(copy[key] ?? '').matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();
      const enPlaceholders = [...(english[key] ?? '').matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();

      expect(nePlaceholders, key).toEqual(enPlaceholders);
    }
  });

  it('writes every Nepali validation sentence in Devanagari', () => {
    for (const key of keys) {
      if (key === 'validation.listSeparator') {
        continue;
      }

      const withoutExamples = (copy[key] ?? '')
        // Placeholders are written in Latin in both catalogues.
        .replace(/\{\w+\}/g, '')
        // The email and url sentences carry a deliberate Latin example, and a
        // file size is written KB in Nepali as it is in English.
        .replace(/name@example\.com|https:\/\/|KB/g, '');

      expect(withoutExamples, key).not.toMatch(/[A-Za-z]/);
    }
  });
});
