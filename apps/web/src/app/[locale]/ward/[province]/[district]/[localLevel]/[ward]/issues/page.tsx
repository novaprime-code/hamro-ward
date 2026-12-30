import Link from 'next/link';
import { notFound } from 'next/navigation';

import { IssueFilterForm } from '@/components/civic/issue-filters';
import { IssueList } from '@/components/civic/issue-list';
import { StateNotice } from '@/components/civic/state-notice';
import { isLocale, formatNumber } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { fetchWard, fetchWardIssues, pick } from '@/lib/api';
import { isFiltered, issueQuery, LIFECYCLE_STATUSES, readIssueFilters } from '@/lib/issues';

type PageParams = {
  locale: string;
  province: string;
  district: string;
  localLevel: string;
  ward: string;
};

export async function generateMetadata({ params }: { params: Promise<PageParams> }) {
  const { locale, province, district, localLevel, ward } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const t = translator(await getMessages(locale));
  const path = `/${locale}/ward/${province}/${district}/${localLevel}/${ward}/issues`;

  /*
   * Not indexed. The reports themselves are, each at its own address; a paged
   * list of them is the same content sliced, and letting a search engine index
   * page 3 of it competes with the pages that should win.
   */
  return { title: t('ward.issues'), alternates: { canonical: path }, robots: { index: false, follow: true } };
}

/**
 * Every published report in one ward (`HW-E11-F02-T03`; 09 §5.7).
 *
 * A page of its own rather than a longer section on the ward page, for two
 * reasons. The ward page is the most-visited page on the site and is cached
 * by URL (ISR); reading `?page=` there would make every visit dynamic, for a
 * list most readers never scroll to. And reports accumulate — a ward with
 * sixty of them needs a second page to exist, or forty of them are reachable
 * only by someone who already holds the code.
 *
 * It can be narrowed by category and status (FR-ISS-11), both in the URL.
 * Newest first is the order the API gives and the only one this page offers.
 */
export default async function WardIssuesPage({
  params,
  searchParams,
}: {
  params: Promise<PageParams>;
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const { locale, province, district, localLevel, ward } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  const wardNumber = Number(ward);

  if (!Number.isInteger(wardNumber) || wardNumber < 1) {
    notFound();
  }

  const query = await searchParams;
  const asked = Number(typeof query.page === 'string' ? query.page : '1');
  const page = Number.isInteger(asked) && asked > 0 ? asked : 1;

  const filters = readIssueFilters(query);
  const filtered = isFiltered(filters);

  const path = `${province}/${district}/${localLevel}`;
  const t = translator(await getMessages(locale));

  const [place, issues] = await Promise.all([fetchWard(path, wardNumber), fetchWardIssues(path, wardNumber, page, filters)]);

  // Checked one at a time, not as `!place.ok || !issues.ok`: that reads
  // better and tells the compiler nothing, so neither branch narrows and
  // `status` is unreachable on both.
  const unavailable = (
    <div className="pt-6">
      <StateNotice tone="neutral" title={t('error.unavailable')}>
        {t('error.unavailableHelp')}
      </StateNotice>
    </div>
  );

  if (!place.ok) {
    if (place.status === 404) {
      notFound();
    }

    return unavailable;
  }

  if (!issues.ok) {
    if (issues.status === 404) {
      notFound();
    }

    return unavailable;
  }

  const copy = Object.fromEntries(
    [
      ...LIFECYCLE_STATUSES.map((status) => `issue.status.${status}` as const),
      'ward.issuesFilterCategory' as const,
      'ward.issuesFilterAllCategories' as const,
      'ward.issuesFilterStatus' as const,
      'ward.issuesFilterAllStatuses' as const,
      'ward.issuesFilterApply' as const,
      'ward.issuesFilterClear' as const,
    ].map((key) => [key, t(key)]),
  );

  const { total, per_page: perPage } = issues.data.meta;
  const pages = Math.max(1, Math.ceil(total / perPage));
  const wardPath = `/${locale}/ward/${path}/${wardNumber}`;
  const listPath = `${wardPath}/issues`;
  const options = issues.data.meta.filters ?? { categories: [], statuses: [] };

  // A ward whose reports are all of one kind has nothing to choose between.
  // Once something is chosen the form stays, or there is no way back.
  const hasChoice = options.categories.length > 1 || options.statuses.length > 1;
  const hasReports = total > 0 || options.categories.length > 0;
  const wardName = pick(place.data.name, locale);

  // A page past the end is a 404 rather than an empty list: it is a URL
  // somebody edited or a stale link, and an empty page would look like a ward
  // whose reports had been deleted.
  if (page > pages && total > 0) {
    notFound();
  }

  return (
    <div className="space-y-6 pt-6">
      <header className="space-y-1">
        <p className="text-sm text-muted-foreground">
          <Link className="underline" href={wardPath}>
            {wardName} · {pick(place.data.local_level.name, locale)}
          </Link>
        </p>
        <h1 className="font-display text-[26px] font-bold">{t('ward.issues')}</h1>
        <p className="text-[15px] text-muted-foreground">
          {!hasReports
            ? t('ward.issuesHelp')
            : t(filtered ? 'ward.issuesMatching' : 'ward.issuesCount', { count: formatNumber(total, locale) })}
        </p>
      </header>

      {hasReports && (hasChoice || filtered) ? (
        <IssueFilterForm action={listPath} filters={filters} options={options} locale={locale} copy={copy} />
      ) : null}

      {!hasReports ? (
        <StateNotice tone="neutral" title={t('ward.issuesEmpty')}>
          {t('ward.issuesEmptyHelp')}
        </StateNotice>
      ) : total === 0 ? (
        <StateNotice tone="neutral" title={t('ward.issuesNoMatch')}>
          {t('ward.issuesNoMatchHelp')}
        </StateNotice>
      ) : (
        <>
          <IssueList issues={issues.data.data} locale={locale} copy={copy} />

          {pages === 1 ? null : (
            <nav className="flex items-center justify-between gap-3" aria-label={t('ward.issues')}>
              {page > 1 ? (
                <Link className="underline" href={`${listPath}${issueQuery(filters, page - 1)}`} rel="prev">
                  {t('ward.issuesNewer')}
                </Link>
              ) : (
                <span />
              )}

              <span className="text-sm text-muted-foreground">
                {t('ward.issuesPage', { page: formatNumber(page, locale), pages: formatNumber(pages, locale) })}
              </span>

              {page < pages ? (
                <Link className="underline" href={`${listPath}${issueQuery(filters, page + 1)}`} rel="next">
                  {t('ward.issuesOlder')}
                </Link>
              ) : (
                <span />
              )}
            </nav>
          )}
        </>
      )}
    </div>
  );
}
