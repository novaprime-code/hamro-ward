/**
 * A rejected field, said in the language the reader is reading
 * (`HW-E15-F03-T02`).
 *
 * The sibling of `refusals.ts`, for the other half of what an API can refuse.
 * A refusal says the whole request is not allowed; a validation error says one
 * field is wrong, and says it once per field. Both arrived in English.
 *
 * The API cannot translate these for the same reason it cannot translate a
 * refusal: the reader's language lives in the URL the browser served, and
 * reaches the API only as an `Accept-Language` header that nothing there reads
 * (`D-106`, `06` §16). So a 422 carries `errors`, Laravel's English, and
 * `rules`, the same facts as a rule name with its arguments. This module turns
 * a rule into a key and writes the sentence from the catalogue the page
 * already has.
 *
 * The field's name comes from the form, not from the API or from a catalogue
 * of its own: the form has already written a label next to that input, and a
 * sentence about "शीर्षक" should use the same word the label does rather than
 * a second translation of it that might drift.
 *
 * Laravel's English stays the last resort, per field — for a rule this build
 * has no copy for, and for a field the form gave no label for. A sentence in
 * the wrong language that says what is wrong beats one in the right language
 * that says "something is wrong".
 */

import { formatNumber, type Locale } from '@/i18n/config';

/** One rule a field failed, as the API reports it. */
export type FieldRule = {
  /** The rule's name, e.g. 'required' or 'min'. */
  rule: string;
  /** Its arguments, e.g. ['10'] for min:10. */
  parameters: string[];
  /** For the size rules, what is being measured: 'string', 'numeric', 'array' or 'file'. */
  type?: string;
};

/** The size rules, whose sentence differs by what they measure. */
const SIZED = new Set(['min', 'max', 'between', 'size']);

/**
 * The rules this build can write a sentence for, which is also the guard
 * against keying copy on a string that came off the wire.
 */
const KNOWN = new Set([
  'required',
  'string',
  'integer',
  'numeric',
  'boolean',
  'array',
  'email',
  'url',
  'uuid',
  'date',
  'in',
  'enum',
  'confirmed',
  'min',
  'max',
  'between',
  'size',
]);

/**
 * The failed rules in a 422 body, or an empty map for anything else.
 *
 * Every field is checked rather than trusted: this is a response body, and a
 * rule name is about to become a lookup key.
 */
export function readFieldRules(body: unknown): Record<string, FieldRule[]> {
  if (typeof body !== 'object' || body === null) {
    return {};
  }

  const rules = (body as { rules?: unknown }).rules;

  if (typeof rules !== 'object' || rules === null) {
    return {};
  }

  const out: Record<string, FieldRule[]> = {};

  for (const [field, list] of Object.entries(rules)) {
    if (!Array.isArray(list)) {
      continue;
    }

    const parsed: FieldRule[] = [];

    for (const entry of list) {
      if (typeof entry !== 'object' || entry === null) {
        continue;
      }

      const { rule, parameters, type } = entry as { rule?: unknown; parameters?: unknown; type?: unknown };

      if (typeof rule !== 'string' || rule === '') {
        continue;
      }

      parsed.push({
        rule,
        parameters: Array.isArray(parameters) ? parameters.filter((p): p is string => typeof p === 'string') : [],
        ...(typeof type === 'string' ? { type } : {}),
      });
    }

    if (parsed.length > 0) {
      out[field] = parsed;
    }
  }

  return out;
}

/**
 * The catalogue key for a rule, or null where this build has no copy for it.
 *
 * A size rule keys on what it measures, because "at least 10 characters" and
 * "at least 10" are different sentences and only one of them is true.
 */
export function validationKey(rule: FieldRule): string | null {
  if (!KNOWN.has(rule.rule)) {
    return null;
  }

  if (SIZED.has(rule.rule)) {
    const type = rule.type === undefined || rule.type === '' ? 'string' : rule.type;

    return `validation.${rule.rule}.${type}`;
  }

  return `validation.${rule.rule}`;
}

/**
 * The sentence for one field.
 *
 * The first failed rule wins: a field that is both too short and not an email
 * address gets one sentence, because an input can show one message and the
 * first is the one Laravel's own English would have shown.
 */
export function fieldSentence(
  rules: FieldRule[],
  english: string,
  label: string | undefined,
  copy: Record<string, string>,
  locale: Locale,
): string {
  const first = rules[0];

  if (first === undefined || label === undefined || label === '') {
    return english;
  }

  const key = validationKey(first);
  const template = key === null ? undefined : copy[key];

  if (template === undefined || template.trim() === '') {
    return english;
  }

  const [one, two] = first.parameters;

  return template
    .replaceAll('{field}', label)
    .replaceAll('{min}', numberOrText(one, locale))
    .replaceAll('{max}', numberOrText(SIZED.has(first.rule) && two !== undefined ? two : one, locale))
    .replaceAll('{values}', first.parameters.join(copy['validation.listSeparator'] ?? ', '));
}

/**
 * A parameter rendered for a reader: as a number where it is one, so that a
 * Nepali sentence reads १० rather than 10, and as given where it is not.
 */
function numberOrText(value: string | undefined, locale: Locale): string {
  if (value === undefined) {
    return '';
  }

  const asNumber = Number(value);

  return Number.isFinite(asNumber) ? formatNumber(asNumber, locale) : value;
}

/**
 * Every rejected field of a 422, as sentences to put under the inputs.
 *
 * `english` is what the API said per field, and stays the fallback for each
 * field on its own: one field falling back does not drag the others into
 * English with it.
 */
export function fieldSentences(
  rules: Record<string, FieldRule[]>,
  english: Record<string, string>,
  labels: Record<string, string>,
  copy: Record<string, string>,
  locale: Locale,
): Record<string, string> {
  const out: Record<string, string> = {};

  for (const [field, text] of Object.entries(english)) {
    out[field] = fieldSentence(rules[field] ?? [], text, labels[field], copy, locale);
  }

  return out;
}
