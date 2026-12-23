/**
 * Photographs on a report, from the browser's side (HW-E12-F01; FR-MED-03,
 * FR-MED-04).
 *
 * The sequence is two steps and that is deliberate. A photograph is uploaded
 * on its own, as soon as it is chosen, and the report is submitted afterwards
 * naming the ids it got back. One request carrying both would mean a person
 * on a ward-office connection waits for four megabytes to finish before
 * learning their title is too short — and a failed submission would take the
 * upload down with it.
 *
 * Nothing here can reach a photograph that has not been approved. The upload
 * answers with an id and no URL; the picker shows the local file it already
 * holds. That is the whole of FR-MED-03 on this side: there is no address to
 * leak, because the API never sends one.
 */

import { downscale } from '@/lib/downscale';
import { firstError, fortifyUpload } from '@/lib/fortify';

/** How many a report may carry — FR-ISS-01, the server's `media.max_per_issue`. */
export const MAX_PHOTOS = 3;

/**
 * One photograph as this screen knows it.
 *
 * `preview` is an object URL for the file in the browser's own memory, never
 * anything from the server. `mediaId` is null until the upload answers, and
 * only a `ready` photograph is sent with the report.
 */
export type DraftPhoto = {
  /** Local to this screen: the list needs a stable key before an id exists. */
  key: string;
  name: string;
  preview: string;
  status: 'uploading' | 'ready' | 'failed';
  mediaId: string | null;
  error: string | null;
};

/** The ids to name on submission: the ones that actually arrived. */
export function readyIds(photos: DraftPhoto[]): string[] {
  return photos.filter((photo) => photo.status === 'ready' && photo.mediaId !== null).map((photo) => photo.mediaId as string);
}

/** True while any photograph is still on its way, so submission can wait. */
export function uploading(photos: DraftPhoto[]): boolean {
  return photos.some((photo) => photo.status === 'uploading');
}

/**
 * Shrink and send one photograph, answering with its id or with a message.
 *
 * The downscale comes first and is not optional: FR-MED-04 is about the
 * person's data allowance, and a browser that cannot re-encode the file
 * sends the original rather than refusing — the server decides what it
 * accepts, and says so in words this screen can show.
 */
export async function uploadPhotograph(
  slugPath: string,
  file: File,
): Promise<{ id: string } | { error: string }> {
  const shrunk = await downscale(file);

  const form = new FormData();
  form.append('photo', shrunk.file, shrunk.file.name);

  const response = await fortifyUpload(`/api/v1/uploads/${slugPath}`, form);

  if (response.status === 201) {
    const id = (response.body as { data?: { id?: unknown } } | null)?.data?.id;

    return typeof id === 'string' ? { id } : { error: 'unknown' };
  }

  return { error: firstError(response.body) ?? 'unknown' };
}
