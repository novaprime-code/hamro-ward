import { cookies } from 'next/headers';

/**
 * Which gatehouse the report page should already be showing when its HTML
 * arrives (`HW-E11-F02-T05`, `09` §9.2).
 *
 * The flow asks `fetchMe` who is reading before it draws anything, and until
 * that answer comes back there is nothing on the screen. The timing gate
 * measured what that costs: the page's largest element is the sign-in panel,
 * and it painted at ~2.6 s where sign-in's server-rendered prose paints at
 * 0.64 s, with the document complete and the DOM ready at 0.6 s. The two
 * seconds in between are the client bundle downloading, parsing and running,
 * and then one throttled round trip to find out the one thing the server could
 * have said in the HTML.
 *
 * So the server asks instead, and the visitor gets a painted answer rather
 * than an empty box. Both gatehouses this can return are pure copy — a title,
 * a sentence and two links — so they need no data the server lacks.
 *
 * `null` means "say nothing, let the flow ask": either the visitor is signed
 * in and verified, in which case the flow has real work to do that this
 * function is not doing (their saved wards, the municipality's form), or the
 * API could not be reached at all. Claiming "signed out" on an unreachable API
 * would show a reporter a sign-in button they do not need; leaving it to the
 * client keeps that case exactly as it was.
 *
 * Why not read the session cookie, which would save even this call: Laravel
 * starts a session for guests too, so `hamro-ward-session` is present for
 * anyone who has so much as loaded the sign-in page. Its presence says nothing
 * about whether anyone is signed in, and its absence is not worth a branch of
 * its own.
 */
export type ViewerGate = 'signed-out' | 'unverified' | null;

const ORIGIN = process.env.API_INTERNAL_URL ?? 'http://127.0.0.1:8000';

export async function viewerGate(): Promise<ViewerGate> {
  const jar = await cookies();
  const header = jar.toString();

  /*
   * No cookies at all means nobody can be signed in, and saves the call. This
   * is the common case on a link opened from a search result or a ward page.
   */
  if (header === '') {
    return 'signed-out';
  }

  try {
    const response = await fetch(`${ORIGIN}/api/v1/me`, {
      headers: { Accept: 'application/json', Cookie: header },
      cache: 'no-store',
    });

    if (response.status === 401 || response.status === 419) {
      return 'signed-out';
    }

    if (response.status !== 200) {
      return null;
    }

    const body = (await response.json()) as { data?: { email_verified?: boolean } };

    if (body.data === undefined) {
      return null;
    }

    return body.data.email_verified === true ? null : 'unverified';
  } catch {
    // Unreachable API: see the note above on why this is not "signed out".
    return null;
  }
}
