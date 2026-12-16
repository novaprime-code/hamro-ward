import { notFound } from 'next/navigation';

import { MyReport } from '@/components/account/my-report';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { accountCopy } from '@/lib/account-copy';

/**
 * One of the citizen's own reports (HW-E30-F03-T02).
 *
 * The tracking code is in the path, which is deliberate here and was
 * deliberately avoided on the receipt: the receipt is the first and only time
 * the code is shown to somebody who has not saved it, so it stays out of
 * history and referrers. By the time a person is on this page they reached it
 * from their own signed-in list, and a URL they can bookmark is the point.
 *
 * The code is NOT validated here. The API normalises it — lower case, missing
 * dash, Crockford's look-alikes — and answers the same 404 for a malformed
 * code as for somebody else's, so a check in the web tier could only disagree
 * with the API about what a code is.
 */
export async function generateMetadata({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));

  return { title: t('account.reports.one.title'), robots: { index: false, follow: false } };
}

export default async function Page({
  params,
}: {
  params: Promise<{ locale: string; code: string }>;
}) {
  const { locale, code } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  return <MyReport code={code} copy={await accountCopy(locale)} locale={locale} />;
}
