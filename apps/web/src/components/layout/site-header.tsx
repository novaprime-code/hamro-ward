import { Search } from 'lucide-react';
import Link from 'next/link';

import { buttonVariants } from '@workspace/ui/components/button';
import { AccountArea } from '@/components/layout/account-area';
import { BetaBanner } from '@/components/layout/beta-banner';
import type { Locale } from '@/i18n/config';

export function SiteHeader({
  locale,
  siteName,
  switchLabel,
  searchLabel,
  banner,
  accountLabels,
}: {
  locale: Locale;
  siteName: string;
  switchLabel: string;
  searchLabel: string;
  /**
   * The beta notice, rendered inside this header rather than above it.
   *
   * It used to be a sibling of <header>, <main> and <footer> in the layout,
   * which left it in no landmark at all: a screen reader moving by landmark
   * skipped the one line on the page that says the data may be wrong. It
   * belongs to the banner either way, so it lives in the banner.
   */
  banner: string;
  accountLabels: {
    signIn: string;
    account: string;
    myWards: string;
    myReports: string;
    settings: string;
    signOut: string;
    verifyPending: string;
  };
}) {
  const other: Locale = locale === 'ne' ? 'en' : 'ne';

  return (
    <header className="border-b border-border bg-card">
      <BetaBanner message={banner} />

      <div className="mx-auto flex w-full max-w-[var(--content-width)] items-center justify-between gap-3 px-4 py-2">
        <Link href={`/${locale}`} className="whitespace-nowrap font-display text-xl font-bold">
          {siteName}
        </Link>

        <div className="flex items-center gap-1">
          {/* Search is a link to a page, not a box in the header. A box here
              would need JavaScript to be useful and would take space on a
              phone from the one element that matters on every screen, which is
              the ward. The page it opens works with the keyboard alone. */}
          <Link
            href={`/${locale}/search`}
            className={buttonVariants({ variant: 'ghost', size: 'sm' })}
            aria-label={searchLabel}
          >
            <Search aria-hidden="true" />
            <span className="sr-only sm:not-sr-only">{searchLabel}</span>
          </Link>

          {/* buttonVariants + asChild rather than <Button onClick={router.push}>:
              this stays a real link, so it is crawlable, middle-clickable and
              works before JavaScript arrives — which on a 3G phone is most of
              the time the page is on screen. */}
          {/* font-incidental, because this link is the only Devanagari on an
              otherwise Latin page and a webfont is downloaded for one glyph as
              readily as for a thousand: this word alone was costing every
              English page 370 KB (`D-109`, globals.css). */}
          <Link
            href={`/${other}`}
            hrefLang={other}
            lang={other}
            className={`${buttonVariants({ variant: 'ghost', size: 'sm' })} font-incidental`}
          >
            {switchLabel}
          </Link>

          {/* Client-side, after hydration: the HTML above is cached and
              identical for everyone, and must stay that way (12 §11.4). */}
          <AccountArea locale={locale} labels={accountLabels} />
        </div>
      </div>
    </header>
  );
}
