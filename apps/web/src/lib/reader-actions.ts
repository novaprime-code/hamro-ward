import { interpret, type FormOutcome } from '@/lib/account-auth';

/**
 * What a reader may do about a published report without an account
 * (HW-E11-F03-T02, HW-E11-F04; FR-ISS-13, FR-ISS-14).
 */

/** The API's reasons, in the order the form offers them. */
export const FLAG_REASONS = ['personal_data', 'abusive', 'inaccurate', 'spam', 'other'] as const;

export type FlagReason = (typeof FLAG_REASONS)[number];

/** The longest an explanation may be; the API's CHECK says the same. */
export const MAX_FLAG_DETAILS = 1000;

/** `other` says nothing unless it says what. */
export function flagNeedsDetails(reason: FlagReason | null): boolean {
  return reason === 'other';
}

/** Plain fetch, not Fortify's: there is no session to protect with a token. */
export async function sendReaderAction(
  code: string,
  what: 'flags' | 'confirmations',
  body: Record<string, unknown>,
  fallback: string,
): Promise<FormOutcome> {
  const response = await fetch(`/api/v1/issues/${encodeURIComponent(code)}/${what}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    credentials: 'same-origin',
    body: JSON.stringify(body),
  });

  return interpret(
    response.status,
    await response.json().catch(() => null),
    response.headers.get('Retry-After'),
    fallback,
  );
}

/** The count in a confirmation's answer, or null if it is not one. */
export function confirmedCount(body: unknown): number | null {
  const count = (body as { data?: { confirmations_count?: unknown } } | null)?.data?.confirmations_count;

  return typeof count === 'number' && Number.isInteger(count) && count >= 0 ? count : null;
}

/** Which sentence says how many neighbours agree. */
export function confirmationsKey(count: number): 'issue.confirm.none' | 'issue.confirm.one' | 'issue.confirm.many' {
  return count === 0 ? 'issue.confirm.none' : count === 1 ? 'issue.confirm.one' : 'issue.confirm.many';
}
