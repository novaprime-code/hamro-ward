import Link from 'next/link';
import { notFound } from 'next/navigation';

import { Badge } from '@workspace/ui/components/badge';
import { iconFor } from '@/components/civic/category-icon';
import { ConfirmReport } from '@/components/civic/confirm-report';
import { FlagReport } from '@/components/civic/flag-report';
import { IssueTimeline } from '@/components/civic/issue-timeline';
import { Photographs } from '@/components/civic/photographs';
import { ShareButton } from '@/components/civic/share-button';
import { StateNotice } from '@/components/civic/state-notice';
import { StatusBadge } from '@/components/civic/status-badge';
import { isLocale } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { fetchIssueByCode, pick } from '@/lib/api';
import { isForeignLanguage, placeLine, relativeTime, reportedAt } from '@/lib/issues';
import { shareMetadata } from '@/lib/share-metadata';

type PageParams = { locale: string; code: string };

export const revalidate = 60;

export function generateStaticParams(): Record<string, string>[] {
  return [];
}

export async function generateMetadata({ params }: { params: Promise<PageParams> }) {
  const { locale, code } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const result = await fetchIssueByCode(code);

  /*
   * A code that resolves to nothing answers 200 with "no report with that
   * code" rather than a 404, because the page's job is to answer a code a
   * person typed and the generic 404 ("the address may be wrong, or that
   * municipality may not be on Hamro Ward yet") would not tell them what to
   * do. A 404 with better words would need a third consumer of
   * i18n/client-messages, which ships BOTH catalogues to the browser — see
   * there: it is deliberately limited to two components.
   *
   * The one real cost of 200 is a crawler indexing junk codes, so that is
   * what this removes.
   */
  if (!result.ok) {
    return { robots: { index: false, follow: false } };
  }

  const t = translator(await getMessages(locale));
  const issue = result.data;
  const place = `${pick(issue.ward.name, locale)} · ${pick(issue.local_level.name, locale)}`;

  /*
   * The preview says it is a community report, in the title, because a link
   * pasted into a chat group is read as the municipality speaking unless it
   * says otherwise — and this page's whole claim is that a neighbour said it
   * and a moderator let it through (§7, §18).
   */
  const title = `${issue.title} · ${place}`;
  const description = `${t('issue.provenance')} · ${place}`;
  const path = `/${locale}/issue/${issue.public_id}`;

  return {
    title,
    description,
    alternates: { canonical: path },
    ...shareMetadata({ locale, title, description, path, siteName: t('site.name') }),
  };
}

/**
 * One published report (`HW-E11-F02-T03`; 09 §5.7, FR-ISS-08, FR-ISS-09).
 *
 * The address is the tracking code and nothing else — no municipality, no
 * ward — because that is what a citizen was handed on the receipt and what
 * they can read out at a ward office. The code's first four characters name
 * its municipality, so the API resolves it without a path.
 *
 * Everything here is public by the time it arrives: the endpoint answers only
 * approved reports, with no reporter of any kind in the payload, and a
 * coordinate already reduced to the precision the reporter chose. This page
 * cannot leak what it was never sent.
 */
export default async function IssuePage({ params }: { params: Promise<PageParams> }) {
  const { locale, code } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  const messages = await getMessages(locale);
  const t = translator(messages);
  const copy = Object.fromEntries(
    (
      [
        'open',
        'community_confirmed',
        'reported_to_authority',
        'acknowledged',
        'in_progress',
        'resolved',
      ] as const
    ).map((status) => [`issue.status.${status}`, t(`issue.status.${status}`)]),
  );

  const result = await fetchIssueByCode(code);

  if (!result.ok) {
    /*
     * 404 and "cannot reach the API" are different answers and get different
     * screens. A wrong code is the reader's to fix and says so; an unreachable
     * API is ours, and telling somebody their code is wrong when it is not
     * would send them to a ward office to argue about it.
     */
    if (result.status === 404) {
      return (
        <div className="pt-6">
          <StateNotice tone="neutral" title={t('issue.notFound')}>
            {t('issue.notFoundHelp')}
          </StateNotice>
        </div>
      );
    }

    return (
      <div className="pt-6">
        <StateNotice tone="neutral" title={t('error.unavailable')}>
          {t('error.unavailableHelp')}
        </StateNotice>
      </div>
    );
  }

  // What the two reader actions say, and the refusals either can meet. Only
  // those: this page is read far more often than it is acted on.
  const actionCopy = Object.fromEntries(
    Object.entries(messages).filter(([key]) =>
      /^(issue\.(action|confirm|flag)|refusal\.(wait|too-many-(flags|confirmations|attempts))|validation)(\.|$)/.test(key),
    ),
  );
  const turnstileSiteKey = process.env.TURNSTILE_SITE_KEY || null;

  const issue = result.data;
  const Icon = iconFor(issue.category.icon);
  const at = reportedAt(issue);
  const where = placeLine(issue);
  const wardName = pick(issue.ward.name, locale);
  const wardPath = `/${locale}/ward/${issue.ward.slug_path}`;

  return (
    <div className="space-y-6">
      <div className="flex justify-end">
        <ShareButton
          path={`/${locale}/issue/${issue.public_id}`}
          title={issue.title}
          labels={{ share: t('share.button'), copied: t('share.copied'), failed: t('share.copyFailed') }}
        />
      </div>

      <header className="space-y-3">
        <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
          {/* eslint-disable-next-line react-hooks/static-components -- iconFor is a table lookup returning a stable reference, not a new component; see docs/14 §7 */}
          {Icon === null ? null : <Icon aria-hidden="true" className="size-4 shrink-0" />}
          <span>{pick(issue.category.label, locale)}</span>
          <span aria-hidden="true">·</span>
          <Link className="underline" href={wardPath}>
            {t('issue.reportedIn', { ward: wardName, place: pick(issue.local_level.name, locale) })}
          </Link>
        </div>

        <h1 className="font-display text-[26px] font-bold leading-tight" lang={issue.language}>
          {issue.title}
        </h1>

        <div className="flex flex-wrap items-center gap-2">
          <StatusBadge status={issue.lifecycle_status} copy={copy} locale={locale} />
          <time className="text-sm text-muted-foreground" dateTime={at}>
            {relativeTime(at, locale)}
          </time>
        </div>
      </header>

      {/*
        The provenance label, stated before the text rather than after it
        (FR-ISS-06). A reader who scrolls away halfway should already know
        whose claim this is.
      */}
      <section className="space-y-2 rounded-control border border-border bg-muted p-3">
        <Badge variant="neutral">{t('issue.provenance')}</Badge>
        <p className="text-sm text-muted-foreground">{t('issue.provenanceHelp')}</p>
      </section>

      <section className="space-y-2" aria-labelledby="issue-what-heading">
        <h2 id="issue-what-heading" className="font-display text-[21px] font-semibold">
          {t('issue.what')}
        </h2>

        {isForeignLanguage(issue, locale) ? (
          // Immediately above the text it is about, not up with the page
          // furniture. Shown as written, and said so: machine-translating a
          // neighbour's account of a problem would put words in their mouth
          // (§16).
          <p className="text-sm text-muted-foreground">{t('issue.otherLanguage')}</p>
        ) : null}

        <p className="whitespace-pre-line text-[17px] leading-relaxed" lang={issue.language}>
          {issue.description}
        </p>
      </section>

      {where === null ? null : (
        <section className="space-y-2" aria-labelledby="issue-where-heading">
          <h2 id="issue-where-heading" className="font-display text-[21px] font-semibold">
            {t('issue.where')}
          </h2>
          {/*
            What the reporter typed, as they typed it. The coordinate is NOT
            printed: an approximate point is a 100 m grid square (FR-ISS-09)
            and reads as a doorstep in numbers. The map is v0.3.
          */}
          <p className="text-[17px]" lang={issue.language}>
            {where}
          </p>
        </section>
      )}

      {/*
        The photographs (§5.7; HW-E12). Nothing is drawn when a report has
        none, which is most of them — a heading over an empty grid reads as a
        failure to load rather than as an absence.
      */}
      <Photographs
        photographs={issue.photographs}
        caption={t('issue.photographs')}
        alt={t('issue.photographAlt')}
      />

      <ConfirmReport
        code={issue.public_id}
        count={issue.confirmations_count}
        locale={locale}
        copy={actionCopy}
        turnstileSiteKey={turnstileSiteKey}
      />

      <section className="space-y-2" aria-labelledby="issue-timeline-heading">
        <h2 id="issue-timeline-heading" className="font-display text-[21px] font-semibold">
          {t('issue.timeline')}
        </h2>
        <p className="text-sm text-muted-foreground">{t('issue.timelineHelp')}</p>
        <IssueTimeline timeline={issue.timeline} locale={locale} copy={copy} />
      </section>

      <section className="space-y-1 border-t border-border pt-4">
        <h2 className="text-sm font-medium text-muted-foreground">{t('issue.trackingCode')}</h2>
        {/*
          Latin and monospaced whatever the page's language: this is a string
          to copy or read out character by character, and Devanagari numerals
          would make it unreadable to the office it is read to (docs/12 §6).
        */}
        <p className="font-mono text-[17px]" lang="en" dir="ltr">
          {issue.public_id}
        </p>
      </section>

      <p>
        <Link className="underline" href={`${wardPath}/issues`}>
          {t('issue.backToWard', { ward: wardName })}
        </Link>
      </p>

      <FlagReport code={issue.public_id} locale={locale} copy={actionCopy} turnstileSiteKey={turnstileSiteKey} />
    </div>
  );
}
