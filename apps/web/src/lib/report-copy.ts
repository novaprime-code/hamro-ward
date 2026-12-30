import 'server-only';

import type { Locale } from '@/i18n/config';
import { getMessages } from '@/i18n/messages';

/**
 * The report flow's strings for one locale, ready to hand to a client
 * component (the pattern lib/account-copy.ts sets, and for the same reason:
 * the catalogues are server-only, so a client component that imported them
 * would ship both languages to every phone).
 *
 * The `report.` prefix is dropped, so a component asks for `ward.title`.
 *
 * The ward-picking strings come along too, under `wards.*` — the same keys
 * the account screens see, because picking a ward is the same job in both
 * places and §5.5 and §5.6 show the same four relationship labels. Two
 * translations of one label is one translation waiting to go stale, and the
 * one that would go stale is the one nobody on the team reads.
 */
export async function reportCopy(locale: Locale): Promise<Record<string, string>> {
  const messages = await getMessages(locale);
  const copy: Record<string, string> = {};

  for (const [key, value] of Object.entries(messages)) {
    if (key.startsWith('report.')) {
      copy[key.slice('report.'.length)] = value;
    }

    // Shared with every other screen that shows an API refusal; see
    // account-copy.ts.
    if (key.startsWith('refusal.')) {
      copy[key] = value;
    }

    // Likewise the per-field validation sentences (HW-E15-F03-T02): the rule
    // names are the API's, so the copy for them is shared rather than written
    // once per screen.
    if (key.startsWith('validation.')) {
      copy[key] = value;
    }

    // The "we cannot load this right now" pair, shared with the home page,
    // which shows it for the same cause: the municipality list did not
    // arrive (HW-E11-F02-T04).
    if (key.startsWith('error.')) {
      copy[key] = value;
    }

    if (key.startsWith('account.wards.')) {
      copy[key.slice('account.'.length)] = value;
    }
  }

  return copy;
}
