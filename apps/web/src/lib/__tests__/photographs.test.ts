import { describe, expect, it } from 'vitest';

import {
  largest,
  myPhotographUrl,
  type PublishedPhotograph,
  staffPhotographUrl,
} from '@/lib/photographs';
import { type DraftPhoto, MAX_PHOTOS, readyIds, uploading } from '@/lib/photos';

/*
| Photographs on a report, on the browser's side (HW-E12-F01-T03; FR-MED-03).
|
| What is worth testing here is the one rule these helpers carry: a report is
| submitted naming only the photographs that actually arrived, and the bytes
| of an unapproved one are reached through a route scoped to whoever may see
| it — never a URL from the server.
*/

const photo = (over: Partial<DraftPhoto> = {}): DraftPhoto => ({
  key: 'k1',
  name: 'pothole.jpg',
  preview: 'blob:local',
  status: 'ready',
  mediaId: 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
  error: null,
  ...over,
});

describe('readyIds', () => {
  it('names only the photographs that arrived', () => {
    const ids = readyIds([
      photo({ key: 'a', mediaId: 'id-a' }),
      photo({ key: 'b', status: 'uploading', mediaId: null }),
      photo({ key: 'c', status: 'failed', mediaId: null, error: 'Too large' }),
      photo({ key: 'd', mediaId: 'id-d' }),
    ]);

    expect(ids).toEqual(['id-a', 'id-d']);
  });

  /*
   * The server refuses the whole report if it is named an id it cannot
   * attach. A `ready` row with no id should be impossible, and if it ever
   * happened, dropping it costs one photograph where sending it would cost
   * the report.
   */
  it('skips a ready photograph that somehow has no id', () => {
    expect(readyIds([photo({ mediaId: null })])).toEqual([]);
  });

  it('is empty when nothing has been chosen', () => {
    expect(readyIds([])).toEqual([]);
  });
});

describe('uploading', () => {
  it('is true while any photograph is still on its way', () => {
    expect(uploading([photo({ key: 'a' }), photo({ key: 'b', status: 'uploading' })])).toBe(true);
  });

  /*
   * A failed photograph does NOT hold up the report. It is never coming, and
   * a person who has read the reason and decided to send anyway should be
   * able to.
   */
  it('is false when the only unfinished one has failed', () => {
    expect(uploading([photo({ status: 'failed', mediaId: null })])).toBe(false);
  });

  it('is false for an empty list', () => {
    expect(uploading([])).toBe(false);
  });
});

describe('MAX_PHOTOS', () => {
  // FR-ISS-01, and the server's media.max_per_issue. If one moves, all three do.
  it('matches the requirement and the server limit', () => {
    expect(MAX_PHOTOS).toBe(3);
  });
});

describe('largest', () => {
  const variant = (width: number) => ({ url: `https://cdn.example/${width}.webp`, width, height: width });

  it('prefers the large size', () => {
    const published: PublishedPhotograph = { id: 'p1', variants: { sm: variant(480), lg: variant(1600) } };

    expect(largest(published)?.width).toBe(1600);
  });

  it('falls back to the small one', () => {
    expect(largest({ id: 'p1', variants: { sm: variant(480) } })?.width).toBe(480);
  });

  /*
   * A photograph whose variants never landed is skipped rather than drawn as
   * a broken frame — the server logs the missing object, and a reader is not
   * told their municipality's site is broken.
   */
  it('is null when no size exists', () => {
    expect(largest({ id: 'p1', variants: {} })).toBeNull();
  });
});

describe('the private routes', () => {
  it('addresses a moderator’s view inside their municipality', () => {
    expect(staffPhotographUrl('a1b2c3d4', 'media-1', 'lg')).toBe(
      '/api/v1/staff/tenants/a1b2c3d4/media/media-1/lg',
    );
  });

  /*
   * Under the report's own address, which is what makes the ownership check
   * possible: a tracking code of one's own cannot reach a photograph on
   * somebody else's report.
   */
  it('addresses a reporter’s own view under their report', () => {
    expect(myPhotographUrl('abcd-1234567', 'media-1')).toBe(
      '/api/v1/me/issues/abcd-1234567/photos/media-1/sm',
    );
  });

  it('asks for the small size unless told otherwise', () => {
    expect(staffPhotographUrl('a1b2c3d4', 'media-1')).toContain('/sm');
  });
});
