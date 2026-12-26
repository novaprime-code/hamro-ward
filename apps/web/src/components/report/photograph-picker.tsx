'use client';

import { ImagePlus, Loader2, TriangleAlert, X } from 'lucide-react';
import { useEffect, useRef } from 'react';

import { Button } from '@workspace/ui/components/button';
import { formatNumber } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import { type DraftPhoto, MAX_PHOTOS, uploadPhotograph } from '@/lib/photos';

/**
 * Choosing photographs for a report (09 §5.5 field three; FR-MED-03, 04).
 *
 * Each photograph is uploaded the moment it is chosen and shows its own
 * state: on its way, arrived, or refused with the server's own words. The
 * report is not held up by any of it — a person can keep typing while four
 * megabytes go up a ward-office connection, which is the point of uploading
 * here rather than at submission.
 *
 * WHAT IS SHOWN IS THE LOCAL FILE. The thumbnails are object URLs for the
 * files in this browser's memory. Nothing from the server is displayed and
 * there is nothing to display: the upload answers with an id and no address,
 * because the photograph is private until a moderator approves the report
 * (FR-MED-03). The person sees what they chose, which is what they wanted to
 * check anyway.
 *
 * A refused photograph stays in the list, with its reason. Dropping it would
 * leave someone wondering which of the three they picked did not take, and
 * the reason — too large, not an image, a type we cannot read — is usually
 * something they can act on.
 */
export function PhotographPicker({
  copy,
  locale,
  slugPath,
  photos,
  onChange,
}: {
  copy: Record<string, string>;
  locale: Locale;
  /** The municipality's path; uploads are addressed to it, not to the ward. */
  slugPath: string | null;
  photos: DraftPhoto[];
  /*
   * An updater rather than a value, because the uploads land one at a time
   * and each must patch the list as it is by then. Handed a plain array, the
   * second upload to finish would write over the first — it closed over the
   * list as it was before either had started.
   */
  onChange: (update: (current: DraftPhoto[]) => DraftPhoto[]) => void;
}) {
  const input = useRef<HTMLInputElement>(null);

  /*
   * The object URLs are revoked when this screen goes, not when a photograph
   * is removed from the list: a removal rewrites the array, and freeing the
   * URL of an entry that a stale render still points at blanks a thumbnail
   * that is still on screen. Holding them until unmount costs a few hundred
   * kilobytes and nothing else.
   */
  const live = useRef<string[]>([]);

  // Synced in an effect, not written during render: a render can be thrown
  // away or replayed, and a ref written in one that never commits leaves this
  // list describing photographs the user does not have.
  useEffect(() => {
    live.current = photos.map((photo) => photo.preview);
  }, [photos]);

  useEffect(
    () => () => {
      for (const url of live.current) {
        URL.revokeObjectURL(url);
      }
    },
    [],
  );

  const full = photos.length >= MAX_PHOTOS;

  async function add(files: FileList | null) {
    if (files === null || slugPath === null) {
      return;
    }

    const room = MAX_PHOTOS - photos.length;
    const chosen = Array.from(files).slice(0, Math.max(0, room));

    /*
     * Every chosen file is put in the list at once, uploading, and each
     * upload then patches its own entry by key. Reading `photos` inside the
     * callbacks would read the array as it was when this handler started —
     * hence the updater form of onChange throughout.
     */
    const pending: DraftPhoto[] = chosen.map((file) => ({
      key: `${Date.now()}-${Math.random().toString(36).slice(2)}`,
      name: file.name,
      preview: URL.createObjectURL(file),
      status: 'uploading',
      mediaId: null,
      error: null,
    }));

    onChange((current) => [...current, ...pending]);

    await Promise.all(
      chosen.map(async (file, index) => {
        const entry = pending[index];
        const result = await uploadPhotograph(slugPath, file);

        onChange((current) =>
          current.map((photo) =>
            photo.key !== entry.key
              ? photo
              : 'id' in result
                ? { ...photo, status: 'ready', mediaId: result.id }
                : {
                    ...photo,
                    status: 'failed',
                    error: result.error === 'unknown' ? copy['details.photoFailed'] : result.error,
                  },
          ),
        );
      }),
    );
  }

  return (
    <div className="space-y-2">
      <span className="block text-sm font-medium">{copy['details.photosLabel']}</span>
      <p className="text-sm text-muted-foreground">
        {copy['details.photosHint'].replace('{max}', formatNumber(MAX_PHOTOS, locale))}
      </p>

      {photos.length > 0 && (
        <ul className="grid grid-cols-2 gap-2 sm:grid-cols-4">
          {photos.map((photo) => (
            <li key={photo.key} className="relative overflow-hidden rounded-control border border-border">
              {/*
                A plain <img>: the file is in this browser's memory, so
                next/image has nothing to optimise and no loader that can
                read a blob: URL.
              */}
              {/* eslint-disable-next-line @next/next/no-img-element */}
              <img src={photo.preview} alt={photo.name} className="aspect-square w-full object-cover" />

              {photo.status !== 'ready' && (
                <span className="absolute inset-0 flex items-center justify-center bg-background/70">
                  {photo.status === 'uploading' ? (
                    <Loader2 aria-hidden className="size-5 animate-spin text-muted-foreground" />
                  ) : (
                    <TriangleAlert aria-hidden className="size-5 text-destructive" />
                  )}
                </span>
              )}

              <Button
                type="button"
                variant="ghost"
                size="icon"
                onClick={() => onChange((current) => current.filter((candidate) => candidate.key !== photo.key))}
                aria-label={copy['details.photoRemove'].replace('{name}', photo.name)}
                className="absolute right-1 top-1 rounded-full bg-background/90"
              >
                <X aria-hidden />
              </Button>

              {photo.error !== null && <p className="p-1 text-xs text-destructive">{photo.error}</p>}
            </li>
          ))}
        </ul>
      )}

      <input
        ref={input}
        type="file"
        accept="image/jpeg,image/png,image/webp,image/heic,image/heif"
        multiple
        // Hidden from everyone: the button below is the control, and an
        // off-screen input was a second, unnamed stop for a keyboard.
        hidden
        onChange={(event) => {
          void add(event.target.files);
          // Cleared so choosing the same file again still fires a change.
          event.target.value = '';
        }}
      />

      <Button
        type="button"
        variant="outline"
        disabled={full || slugPath === null}
        onClick={() => input.current?.click()}
      >
        <ImagePlus aria-hidden className="size-4" />
        {full ? copy['details.photosFull'] : copy['details.photosAdd']}
      </Button>
    </div>
  );
}
