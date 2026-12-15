import { notFound } from 'next/navigation';

import { SignInForm } from '@/components/account/sign-in-form';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { safeNext } from '@/lib/account-auth';
import { accountCopy } from '@/lib/account-copy';

/**
 * Sign in (HW-E30-F01-T03).
 *
 * A server component that does one thing: pick up the strings for this locale
 * and hand them to the screen, which is a client component because every one
 * of these forms is a conversation with the API rather than a render.
 */

export async function generateMetadata({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));

  return { title: t('account.signIn.title'), robots: { index: false, follow: false } };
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

  const [copy, query] = await Promise.all([accountCopy(locale), searchParams]);

  /*
   * `?next=` is where a screen that sent the citizen here wants them back —
   * the report flow does this. Validated against an allowlist here rather
   * than trusted: an open redirect on the page that asks for a password is a
   * phishing kit wearing our domain. See safeNext.
   */
  const next = safeNext(typeof query.next === 'string' ? query.next : null, locale);

  return (
    <SignInForm copy={copy} locale={locale} next={next} />
  );
}
