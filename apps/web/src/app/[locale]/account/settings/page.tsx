import { notFound } from 'next/navigation';

import { AccountSettings } from '@/components/account/account-settings';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { accountCopy } from '@/lib/account-copy';

/**
 * Account settings (HW-E30-F03-T03).
 *
 * Nothing user-specific is rendered here: the screen asks who is signed in
 * after it loads, as every account screen does, so this page stays as
 * cacheable as the rest of the site (docs/09 §11.4).
 */
export async function generateMetadata({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));

  return { title: t('account.settings.title'), robots: { index: false, follow: false } };
}

export default async function Page({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  return <AccountSettings copy={await accountCopy(locale)} locale={locale} />;
}
