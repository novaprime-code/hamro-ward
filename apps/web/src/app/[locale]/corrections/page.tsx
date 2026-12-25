import { notFound } from 'next/navigation';

import { CorrectionForm } from '@/components/corrections/correction-form';
import type { MunicipalityChoice } from '@/components/corrections/correction-form';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { accountCopy } from '@/lib/account-copy';
import { fetchLocalLevels, pick } from '@/lib/api';
import { pageFromQuery } from '@/lib/corrections';

/**
 * "There is a mistake on this page" (HW-E15-F01-T02, FR-COR-01).
 *
 * The page the reader came from arrives in `?page=`, which is why this is
 * dynamic rather than prerendered: the form shows what is being corrected
 * and the API resolves the record from it.
 *
 * Not indexed. There is nothing here for a search engine — the content is a
 * form — and a correction page in results would be a page readers land on
 * without the context of the page they meant to correct.
 */

/*
 * Never prerendered (`D-076`). The page being corrected is in the query
 * string, so a prerendered render has nothing to show and throws
 * DYNAMIC_SERVER_USAGE the moment it reads one — which is a 500 on the
 * footer link of every page, and how this was found.
 */
export const dynamic = 'force-dynamic';

export async function generateMetadata({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));

  return { title: t('account.corrections.title'), robots: { index: false, follow: false } };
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

  const [copy, query, levels] = await Promise.all([
    accountCopy(locale),
    searchParams,
    fetchLocalLevels(),
  ]);

  /*
   * The chooser's options. Fetched on every page that reaches this form, not
   * only the ones that need it, because the alternative is a second round
   * trip at the moment the reader discovers they have to choose — and the
   * list is the same cached call the landing page already makes.
   *
   * An API that is down leaves the list empty rather than failing the page:
   * a reader who arrived from a municipality page does not need it, and
   * theirs is the correction most likely to be worth having.
   */
  const municipalities: MunicipalityChoice[] = (levels.ok ? levels.data : []).map((level) => ({
    path: level.slug_path,
    label: `${pick(level.name, locale)} — ${pick(level.district, locale)}`,
  }));

  return (
    <CorrectionForm
      copy={copy}
      locale={locale}
      page={pageFromQuery(query.page)}
      municipalities={municipalities}
      turnstileSiteKey={process.env.TURNSTILE_SITE_KEY || null}
    />
  );
}
