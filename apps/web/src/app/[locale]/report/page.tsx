import { notFound } from 'next/navigation';

import { ReportFlow } from '@/components/report/report-flow';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { reportCopy } from '@/lib/report-copy';

/**
 * Report an issue (HW-E11-F02-T01, T02; docs/09 §5.5).
 *
 * The municipality list is NOT sent with the page, though it was until
 * `HW-E11-F02-T04`. There are 753 of them and the picker holds all of them, so
 * sending the list made this a 231 KB document for everyone who opened it —
 * including the signed-out visitor who cannot reach the picker and is about to
 * be shown a sign-in gate. The flow fetches it once it knows otherwise
 * (`lib/local-levels.ts`). §17's preference for sending it early still holds
 * for a reporter; it never applied to a visitor who bounces.
 *
 * Everything about the citizen — who they are, which wards they saved, and
 * whether this municipality is accepting reports — is asked for by the client
 * component afterwards, so this page varies by nobody and the flow can be
 * reached from a cached link.
 *
 * `?at=province/district/local-level&ward=4` prefills step 1, which is how a
 * ward page hands over (§5.5: "Prefilled if coming from a ward page").
 */
/*
 * Dynamic, because the page reads `?at=` and `?ward=` to prefill step 1.
 *
 * Without this Next inferred the route from the locale layout's
 * generateStaticParams and tried to prerender it, then hit `await
 * searchParams` racing a cached fetch in the same Promise.all and threw
 * DYNAMIC_SERVER_USAGE instead of bailing out to a dynamic render. The page
 * returned 500 in production while working perfectly under `next dev`, which
 * renders everything dynamically and so cannot show the fault.
 *
 * Marking it here rather than reordering the awaits says the true thing: a
 * page whose content depends on the query string is not static. The race
 * itself is gone now that the municipality list is no longer fetched here
 * (`HW-E11-F02-T04`), but the reason for the marking is not: `?at=` and
 * `?ward=` still decide what step 1 shows.
 */
export const dynamic = 'force-dynamic';

export async function generateMetadata({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));

  // Not indexed: it is a form that needs an account, and a search result
  // leading to a sign-in gate helps nobody.
  return { title: t('report.title'), robots: { index: false, follow: false } };
}

export default async function Page({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string }>;
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  const [copy, query] = await Promise.all([reportCopy(locale), searchParams]);

  const at = typeof query.at === 'string' ? query.at : null;
  const ward = Number(typeof query.ward === 'string' ? query.ward : '');

  return (
    <ReportFlow
      copy={copy}
      locale={locale}
      turnstileSiteKey={process.env.TURNSTILE_SITE_KEY || null}
      // Only a well-formed pair counts; anything else starts at step 1, which
      // is the honest answer to a link somebody edited by hand.
      initialWard={at !== null && Number.isInteger(ward) && ward > 0 ? { slugPath: at, wardNumber: ward } : null}
    />
  );
}
