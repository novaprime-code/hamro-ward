import { fortifyRequest, readXsrfToken, type FortifyResponse } from '@/lib/fortify';

/**
 * Settings: taking the data out, and closing the account
 * (HW-E30-F03-T03; docs/12 §15).
 *
 * These are the two things on this platform a citizen can do that nobody can
 * do for them and nobody can undo. The API's shape says so — the deletion
 * asks for the password again and answers 202 rather than 204 — and this file
 * carries that shape through to the screen rather than flattening it.
 */

/** What the API says once a deletion is under way. */
export type DeletionState = {
  status: string;
  requested_at: string | null;
  completes_after: string | null;
};

export function readDeletionState(body: unknown): DeletionState | null {
  if (typeof body !== 'object' || body === null || !('data' in body)) {
    return null;
  }

  const data = (body as { data: unknown }).data;

  if (typeof data !== 'object' || data === null) {
    return null;
  }

  const row = data as Record<string, unknown>;

  return {
    status: typeof row.status === 'string' ? row.status : '',
    requested_at: typeof row.requested_at === 'string' ? row.requested_at : null,
    completes_after: typeof row.completes_after === 'string' ? row.completes_after : null,
  };
}

export function deleteAccount(password: string): Promise<FortifyResponse> {
  return fortifyRequest('DELETE', '/api/v1/me', { password });
}

/**
 * Why the API refused, as a code the screen can translate.
 *
 * Every problem document on this API writes its `detail` in English, so
 * showing it would put an English sentence on a Nepali form -- which is what
 * this screen did until it was driven in a browser. The deletion endpoint
 * carries a `reason` for exactly this, as the reporting scope does
 * (lib/report.ts), so the words come from the catalogue and the API only says
 * which words.
 */
export function refusalReason(body: unknown): string | null {
  if (typeof body !== 'object' || body === null || !('reason' in body)) {
    return null;
  }

  const reason = (body as { reason: unknown }).reason;

  return typeof reason === 'string' && reason !== '' ? reason : null;
}

/** Hands a blob to the browser as a saved file. */
export type SaveFile = (blob: Blob, filename: string) => void;

/**
 * The real one: a link, clicked, then thrown away.
 *
 * The object URL has to be revoked. Without it the whole export -- every
 * report the account ever filed -- stays alive in the tab until it is closed,
 * which on a shared phone is the one place it should not be.
 */
export const saveWithAnchor: SaveFile = (blob, filename) => {
  const url = URL.createObjectURL(blob);

  try {
    const link = document.createElement('a');

    link.href = url;
    link.download = filename;
    document.body.append(link);
    link.click();
    link.remove();
  } finally {
    URL.revokeObjectURL(url);
  }
};

/**
 * Downloads the export.
 *
 * Not fortifyRequest, which reads every answer as JSON: this one IS a file,
 * and parsing it only to serialise it again would put a copy of everything
 * the account holds through the page's own memory for no reason.
 *
 * Returns the HTTP status so the screen can tell "signed out" from "failed",
 * which is the only distinction it needs here.
 *
 * `save` is a parameter so that the decision -- fetch, check, then save under
 * this name -- can be tested without a DOM. The suite runs in node (see
 * vitest.config.ts), and adding jsdom to assert that an anchor was clicked
 * would be a heavier change to this project than the thing being asserted.
 */
export async function downloadExport(save: SaveFile = saveWithAnchor): Promise<number> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const token = readXsrfToken(document.cookie);

  if (token !== null) {
    headers['X-XSRF-TOKEN'] = token;
  }

  const response = await fetch('/api/v1/me/export', {
    method: 'GET',
    headers,
    credentials: 'same-origin',
    cache: 'no-store',
  });

  if (!response.ok) {
    return response.status;
  }

  save(await response.blob(), 'hamro-ward-account.json');

  return response.status;
}
