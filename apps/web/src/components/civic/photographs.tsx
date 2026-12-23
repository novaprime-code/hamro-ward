import { ImageOff, Loader2 } from 'lucide-react';

import { type PendingPhotograph, type PublishedPhotograph, largest } from '@/lib/photographs';

/*
 * Plain <img>, not next/image, everywhere in this file.
 *
 * The published photographs live in an object bucket whose host is
 * configuration (MEDIA_PUBLIC_URL), so next/image would need a
 * remotePatterns entry per deployment and would fail closed on a
 * municipality whose bucket nobody remembered to list. The pending ones are
 * served by an API route behind a session check, which no image optimiser
 * can read at all.
 *
 * What next/image would buy — resizing — is already done: the server stores
 * exactly the two sizes these screens ask for (config/media.php).
 */
/* eslint-disable @next/next/no-img-element */

/**
 * The photographs on an approved report (§5.7; FR-MED-03).
 *
 * Only published ones ever reach here: the API filters by visibility and
 * sends a URL for nothing else, so there is no state in which this component
 * could show a photograph the public may not see.
 *
 * `loading="lazy"` because a ward page's reader often never scrolls this far,
 * and the long edge is 1,600 pixels.
 */
export function Photographs({
  photographs,
  caption,
  alt,
}: {
  photographs: PublishedPhotograph[];
  /** The section heading, already translated. */
  caption: string;
  /**
   * The alternative text, already translated and the same for each: nobody
   * has described these pictures, and inventing a description from the
   * report's title would be a claim about what is in them.
   */
  alt: string;
}) {
  const shown = photographs.map((photo) => ({ photo, variant: largest(photo) })).filter((entry) => entry.variant !== null);

  if (shown.length === 0) {
    return null;
  }

  return (
    <section className="space-y-2" aria-labelledby="issue-photographs-heading">
      <h2 id="issue-photographs-heading" className="font-display text-[21px] font-semibold">
        {caption}
      </h2>

      <ul className="grid grid-cols-1 gap-2 sm:grid-cols-2">
        {shown.map(({ photo, variant }) => (
          <li key={photo.id} className="overflow-hidden rounded-control border border-border">
            <img
              src={variant?.url}
              alt={alt}
              width={variant?.width}
              height={variant?.height}
              loading="lazy"
              className="h-auto w-full"
            />
          </li>
        ))}
      </ul>
    </section>
  );
}

/**
 * The photographs on a report the public cannot see yet — for the moderator
 * deciding it, and for the reporter who sent it.
 *
 * Every photograph is listed, including the ones still being processed and
 * the ones that failed, which is the point. A moderator deciding a report
 * should know a picture is coming rather than decide from a gallery that is
 * quietly short; a reporter should be told which of the three they chose
 * could not be read.
 *
 * `urlFor` is passed in because the two readers reach the same bytes by
 * different routes — one by membership, one by ownership — and neither
 * screen should be able to construct the other's.
 */
export function PendingPhotographs({
  photographs,
  copy,
  urlFor,
}: {
  photographs: PendingPhotograph[];
  /** `alt`, `processing` and `failed`, already translated. */
  copy: { alt: string; processing: string; failed: string };
  urlFor: (mediaId: string) => string;
}) {
  if (photographs.length === 0) {
    return null;
  }

  return (
    <ul className="grid grid-cols-2 gap-2 sm:grid-cols-4">
      {photographs.map((photo) => (
        <li key={photo.id} className="overflow-hidden rounded-control border border-border">
          {photo.status === 'ready' ? (
            <img
              src={urlFor(photo.id)}
              alt={copy.alt}
              loading="lazy"
              className="aspect-square w-full object-cover"
            />
          ) : (
            <p className="flex aspect-square w-full flex-col items-center justify-center gap-1 p-2 text-center text-xs text-muted-foreground">
              {photo.status === 'failed' ? (
                <ImageOff aria-hidden className="size-5 text-destructive" />
              ) : (
                <Loader2 aria-hidden className="size-5 animate-spin" />
              )}
              {photo.status === 'failed' ? copy.failed : copy.processing}
            </p>
          )}
        </li>
      ))}
    </ul>
  );
}
