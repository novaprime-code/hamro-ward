import { notFound } from 'next/navigation';

import { MyReports } from '@/components/account/my-reports';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { accountCopy } from '@/lib/account-copy';

/**
 * My reports (HW-E30-F03-T02).
 *
 * Nothing is fetched here. Unlike My wards, which needs the public list of
 * municipalities to offer a picker, this screen has no public data in it at
 * all: every row is one person's own, so every row is the client's to fetch
 * with the session cookie. The server's job is the copy and the locale.
 */
export async function generateMetadata({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));

  return { title: t('account.reports.title'), robots: { index: false, follow: false } };
}

export default async function Page({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  return <MyReports copy={await accountCopy(locale)} locale={locale} />;
}
