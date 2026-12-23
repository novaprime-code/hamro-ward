/**
 * Photographs as the API sends them back (HW-E12-F01-T03; FR-MED-03).
 *
 * Two shapes, and the difference between them is the privacy rule rather
 * than a detail of serialisation.
 *
 * A PUBLISHED photograph belongs to an approved report and carries URLs: the
 * public bucket is readable by anyone, so a ward page can simply link it.
 *
 * A PENDING one carries no URL at all, because there is no address that
 * would be safe to put in a response — it is a photograph the public may not
 * see. The two screens that may show it (a moderator's queue, the reporter's
 * own report) fetch the bytes from a route that re-checks the session on
 * every request, built here from the ids.
 */

/** One size of a published photograph. */
export type PhotographVariant = { url: string; width: number; height: number };

export type PublishedPhotograph = {
  id: string;
  /** Keyed by size name — `sm` and `lg` today (config/media.php). */
  variants: Partial<Record<string, PhotographVariant>>;
};

/** One photograph of a report nobody outside has seen yet. */
export type PendingPhotograph = {
  id: string;
  status: 'uploaded' | 'processing' | 'ready' | 'failed';
  width: number | null;
  height: number | null;
  /** The sizes that exist, by name; empty until processing finishes. */
  variants: string[];
  error: string | null;
};

/**
 * The largest size that exists, for showing one photograph on its own.
 *
 * `lg` then `sm`, and null when neither is there. A missing variant is not a
 * bug worth throwing over: the server logs it, the screen shows the ones it
 * has, and a reader is not told their municipality's site is broken.
 */
export function largest(photo: PublishedPhotograph): PhotographVariant | null {
  return photo.variants.lg ?? photo.variants.sm ?? null;
}

/** Where a moderator's browser fetches one pending photograph. */
export function staffPhotographUrl(tenantKey: string, mediaId: string, variant = 'sm'): string {
  return `/api/v1/staff/tenants/${tenantKey}/media/${mediaId}/${variant}`;
}

/** Where a reporter's own browser fetches one of their own photographs. */
export function myPhotographUrl(publicId: string, mediaId: string, variant = 'sm'): string {
  return `/api/v1/me/issues/${publicId}/photos/${mediaId}/${variant}`;
}
