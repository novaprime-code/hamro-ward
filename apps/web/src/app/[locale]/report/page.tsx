import { notFound } from 'next/navigation';

import { ReportFlow } from '@/components/report/report-flow';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { fetchLocalLevels } from '@/lib/api';
import { reportCopy } from '@/lib/report-copy';

/**
 * Report an issue (HW-E11-F02-T01, T02; docs/09 §5.5).
 *
 * The municipality list is fetched on the server, as My wards does: the same
 * public, cacheable list, sent with the page so the picker needs no second
 * round trip on a connection that may not have one to spare (§17).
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
 * page whose content depends on the query string is not static. The
 * municipality list is unaffected — `fetchLocalLevels` is a cached fetch with
 * its own revalidate window, shared across requests whatever this route does.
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

  const [copy, result, query] = await Promise.all([reportCopy(locale), fetchLocalLevels(), searchParams]);

  const at = typeof query.at === 'string' ? query.at : null;
  const ward = Number(typeof query.ward === 'string' ? query.ward : '');

  return (
    <ReportFlow
      copy={copy}
      locale={locale}
      localLevels={result.ok ? result.data : []}
      turnstileSiteKey={process.env.TURNSTILE_SITE_KEY || null}
      // Only a well-formed pair counts; anything else starts at step 1, which
      // is the honest answer to a link somebody edited by hand.
      initialWard={at !== null && Number.isInteger(ward) && ward > 0 ? { slugPath: at, wardNumber: ward } : null}
    />
  );
}
