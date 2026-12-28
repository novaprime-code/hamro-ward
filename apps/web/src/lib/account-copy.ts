import 'server-only';

import type { Copy } from '@/components/account/account-panel';
import type { Locale } from '@/i18n/config';
import { getMessages } from '@/i18n/messages';

/**
 * The account strings for one locale, ready to hand to a client component.
 *
 * The catalogues are server-only on purpose (i18n/messages.ts): a client
 * component that imported them would ship both languages to every phone. The
 * account screens are client components with nowhere to read a locale from,
 * so the page reads the strings here and passes them down as one object.
 *
 * The `account.` prefix is dropped, so a component asks for `signIn.title`.
 *
 * The `refusal.` keys come along too, under their full names: an API refusal
 * can land on the corrections form and on the report flow alike, and the
 * sentence for "you have reached today's limit" should not exist twice in
 * both languages with one copy going stale (`D-106`).
 *
 * So do the `validation.` keys, for the same reason: the rule names they are
 * written against are the API's, and a sentence about a field that is too
 * short belongs in one place (HW-E15-F03-T02).
 *
 * The `issue.` keys come along too, under their full names. My reports draws
 * the same StatusBadge and the same timeline as a ward page does
 * (HW-E30-F03-T02), and those components look a lifecycle state up as
 * `issue.status.resolved` — so either they take the public spelling here, or
 * the six state labels exist twice in both languages and the copy that goes
 * stale is the one nobody on the team reads.
 */
export async function accountCopy(locale: Locale): Promise<Copy> {
  const messages = await getMessages(locale);
  const copy: Copy = {};

  for (const [key, value] of Object.entries(messages)) {
    if (key.startsWith('account.')) {
      copy[key.slice('account.'.length)] = value;
    }

    if (key.startsWith('issue.') || key.startsWith('refusal.') || key.startsWith('validation.')) {
      copy[key] = value;
    }
  }

  return copy;
}
