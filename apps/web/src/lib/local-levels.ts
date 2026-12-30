import type { LocalLevelSummary } from '@/lib/api';

/**
 * The municipality list, fetched by the browser (`HW-E11-F02-T04`).
 *
 * WHY THIS EXISTS. The report page used to be handed the whole list by its
 * server component, whoever was asking. There are 753 local levels in Nepal
 * and the picker holds all of them, so the page was a 231 KB document against
 * sign-in's 37 KB — and a signed-out visitor, who cannot reach the picker at
 * all, paid for every row before being told to sign in. The timing gate
 * (`09` §9.2) is what found it.
 *
 * So the list is fetched here instead, once the flow knows the visitor can use
 * it. That costs a signed-in reporter one round trip the page used to save
 * them, which is the trade `docs/09` §17 had decided the other way when the
 * list was the only thing on the page worth sending early. It is the right way
 * round now: the reporter pays for the list, and the visitor who bounces at
 * the sign-in gate does not.
 *
 * Same origin, because `next.config.ts` rewrites `/api/v1` to Laravel (docs/12
 * §11.2) — no API host in the bundle, and the browser's own cache serves a
 * returning reporter.
 */
export async function fetchLocalLevelsInBrowser(): Promise<LocalLevelSummary[] | null> {
  try {
    const response = await fetch('/api/v1/local-levels', {
      headers: { Accept: 'application/json' },
    });

    if (!response.ok) {
      return null;
    }

    const body = (await response.json()) as { data?: LocalLevelSummary[] };

    return body.data ?? null;
  } catch {
    // Offline, or the API is unreachable. null rather than an empty array:
    // "we could not ask" and "there are none" are different answers, and the
    // flow shows a different thing for each.
    return null;
  }
}
