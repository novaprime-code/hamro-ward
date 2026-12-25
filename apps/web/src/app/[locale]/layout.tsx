import type { Metadata } from 'next';
import { notFound } from 'next/navigation';

import { SiteFooter } from '@/components/layout/site-footer';
import { SiteHeader } from '@/components/layout/site-header';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { fontVariables } from '@/lib/fonts';
import { siteUrl } from '@/lib/site';
import { resolveTheme } from '@/lib/theme';

import './globals.css';


/**
 * Lets Next.js cache the pages under `[locale]` (Incremental Static
 * Regeneration).
 *
 * Without any generateStaticParams, Next treats every page beneath a dynamic
 * segment as dynamic: rendered on every request and sent with
 * `Cache-Control: private, no-store`. The `revalidate` each page exports never
 * took effect, and nothing — not this server, not a CDN — kept a copy.
 *
 * The list is deliberately EMPTY rather than the two locales. Listing them
 * would prerender every locale page at build time, and those pages fetch the
 * API, which does not run during an image build: the image would ship with
 * "data unavailable" baked into its home page. Empty means each page is
 * rendered on its first request and cached from then on, refreshed by its
 * timer or by a signed revalidation (HW-E08-F01-T04). isLocale() in the pages
 * still turns away anything that is not a locale.
 */
export function generateStaticParams(): { locale: string }[] {
  return [];
}

export async function generateMetadata({
  params,
}: {
  params: Promise<{ locale: string }>;
}): Promise<Metadata> {
  const { locale } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));

  return {
    title: { default: t('site.name'), template: `%s · ${t('site.name')}` },
    description: t('site.tagline'),
    // Read at request time from HW_SITE_URL, not baked in as NEXT_PUBLIC_*.
    // A hostname compiled into the bundle would make this image belong to
    // one environment and end promotion (D-015).
    metadataBase: siteUrl(),
    alternates: {
      canonical: `/${locale}`,
      languages: { ne: '/ne', en: '/en', 'x-default': '/ne' },
    },
    /*
     * Share defaults for every page under this locale (§18).
     *
     * The images themselves are not listed here: Next collects them from the
     * opengraph-image files in the route tree, so each page contributes its
     * own card and inherits this one's when it has none. Naming images here
     * would override that and give every ward the same picture.
     *
     * og:locale matters more than usual — without it a crawler guesses from
     * the page language, and Devanagari titles are what it guesses wrong.
     */
    openGraph: {
      type: 'website',
      siteName: t('site.name'),
      title: t('site.name'),
      description: t('site.tagline'),
      locale: locale === 'ne' ? 'ne_NP' : 'en_US',
      alternateLocale: locale === 'ne' ? 'en_US' : 'ne_NP',
      url: `/${locale}`,
    },
    twitter: {
      card: 'summary_large_image',
      title: t('site.name'),
      description: t('site.tagline'),
    },
  };
}

export default async function LocaleLayout({
  children,
  params,
}: {
  children: React.ReactNode;
  params: Promise<{ locale: string }>;
}) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  const messages = await getMessages(locale);
  const t = translator(messages);

  // Read at request time, so changing HW_THEME and restarting is enough —
  // no rebuild, no redeploy of the image.
  const theme = resolveTheme();

  return (
    <html lang={locale} data-theme={theme} className={fontVariables}>
      <body className="flex min-h-dvh flex-col bg-background text-foreground">
        <SiteHeader
          locale={locale}
          siteName={t('site.name')}
          switchLabel={t('locale.switch')}
          banner={t('beta.banner')}
          accountLabels={{
            signIn: t('account.signIn.title'),
            account: t('account.menu.title'),
            myWards: t('account.wards.title'),
            myReports: t('account.reports.title'),
            settings: t('account.settings'),
            signOut: t('account.signIn.signOut'),
            verifyPending: t('account.verify.pending'),
          }}
          searchLabel={t('search.link')}
        />
        <main className="mx-auto w-full max-w-[var(--content-width)] flex-1 px-4 pb-16">{children}</main>
        <SiteFooter
          links={[
            { href: `/${locale}/about`, label: t('footer.about') },
            { href: `/${locale}/sources`, label: t('footer.sources') },
            { href: `/${locale}/privacy`, label: t('footer.privacy') },
          ]}
          corrections={{ locale, label: t('footer.reportError') }}
        />
      </body>
    </html>
  );
}

/*
 * "Report an error" used to be worked out here: a mailto when the operator
 * had an address, and the Sources page until then. Both are gone with
 * HW-E15-F01-T02 — the link now goes to a form, and the form needs the path
 * of the page the reader is on, which a layout is not told. SiteFooter
 * renders CorrectionsLink, which reads it.
 *
 * The operator's address has not stopped mattering: the Sources page still
 * publishes it for anything that is not a correction to a record, which is
 * what it was always the right route for.
 */
