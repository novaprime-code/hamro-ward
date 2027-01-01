import Link from 'next/link';
import { notFound } from 'next/navigation';

import { CorrectionNotes } from '@/components/civic/correction-notes';
import { CoverageLine } from '@/components/civic/coverage-line';
import { IssueList } from '@/components/civic/issue-list';
import { ReportAvailability } from '@/components/civic/report-availability';
import { SeatList } from '@/components/civic/seat-list';
import { ShareButton } from '@/components/civic/share-button';
import { StateNotice } from '@/components/civic/state-notice';
import { WardPlate } from '@/components/civic/ward-plate';
import { isLocale, formatNumber } from '@/i18n/config';
import { getMessages, translator } from '@/i18n/messages';
import { fetchWard, fetchWardIssues, pick } from '@/lib/api';
import { shareMetadata } from '@/lib/share-metadata';

type PageParams = {
  locale: string;
  province: string;
  district: string;
  localLevel: string;
  ward: string;
};

export const revalidate = 60;

/**
 * Empty on purpose: pages are rendered on first request and then cached
 * (ISR), never at build time. See generateStaticParams in [locale]/layout.tsx.
 */
export function generateStaticParams(): Record<string, string>[] {
  return [];
}

export async function generateMetadata({ params }: { params: Promise<PageParams> }) {
  const { locale, province, district, localLevel, ward } = await params;

  if (!isLocale(locale)) {
    return {};
  }

  const result = await fetchWard(`${province}/${district}/${localLevel}`, Number(ward));

  if (!result.ok) {
    return {};
  }

  const t = translator(await getMessages(locale));
  const place = pick(result.data.local_level.name, locale);
  const wardName = pick(result.data.name, locale);
  const title = `${wardName} · ${place}`;
  const path = `/${locale}/ward/${province}/${district}/${localLevel}/${ward}`;

  /*
   * The description is what a reader sees under the card in a chat app, and
   * what a search engine shows. It states coverage rather than teasing: the
   * page's honest claim is that it knows some of this ward's seats and not
   * others, and the preview must not promise more than the page delivers
   * (§7, §18).
   */
  const { held, total } = result.data.coverage;
  const description =
    total > 0
      ? t('share.wardDescription', {
          ward: wardName,
          place,
          held: formatNumber(held, locale),
          total: formatNumber(total, locale),
        })
      : `${wardName}, ${place}`;

  return {
    title,
    description,
    alternates: { canonical: path },
    ...shareMetadata({ locale, title, description, path, siteName: t('site.name') }),
  };
}

/**
 * The ward page — the reason the platform exists (§24).
 *
 * It answers one question, "who represents me here", and shows its working.
 * Two constituencies appear, separated and labelled: the ward's own five seats,
 * and the two elected by the whole municipality. Merging them would imply the
 * mayor is a ward official (docs/02 §4.1).
 *
 * Every seat the catalogue says should exist is listed, whatever is known about
 * it, and the coverage line says how much is confirmed before the reader starts
 * trusting what follows.
 */
export default async function WardPage({ params }: { params: Promise<PageParams> }) {
  const { locale, province, district, localLevel, ward } = await params;

  if (!isLocale(locale)) {
    notFound();
  }

  const wardNumber = Number(ward);

  if (!Number.isInteger(wardNumber) || wardNumber < 1) {
    notFound();
  }

  const path = `${province}/${district}/${localLevel}`;
  const t = translator(await getMessages(locale));

  /*
   * The reports come with the ward rather than after it: two sequential round
   * trips to the same API on a slow connection is one more than this page
   * needs (§17). A failure here is not a failure of the page — the section
   * simply does not appear, because "who represents me" is what the reader
   * came for and a missing list must not take it down with it.
   */
  const [result, reports] = await Promise.all([
    fetchWard(path, wardNumber),
    fetchWardIssues(path, wardNumber),
  ]);

  if (!result.ok) {
    if (result.status === 404) {
      notFound();
    }

    return (
      <div className="pt-6">
        <StateNotice tone="neutral" title={t('error.unavailable')}>
          {t('error.unavailableHelp')}
        </StateNotice>
      </div>
    );
  }

  const data = result.data;
  const place = data.local_level;

  const wardSeats = data.seats.filter((seat) => seat.constituency_level === 'ward');
  const localLevelSeats = data.seats.filter((seat) => seat.constituency_level === 'local_level');

  return (
    <div className="space-y-6">
      <div className="flex justify-end">
        <ShareButton
          path={`/${locale}/ward/${place.slug_path}/${data.ward_number}`}
          title={`${pick(data.name, locale)} · ${pick(place.name, locale)}`}
          labels={{ share: t('share.button'), copied: t('share.copied'), failed: t('share.copyFailed') }}
        />
      </div>

      <WardPlate
        locale={locale}
        wardNumber={data.ward_number}
        label={t('home.wardPlateLabel')}
        place={`${pick(place.name, locale)} · ${pick(place.district, locale)} · ${pick(place.province, locale)}`}
      />

      <section className="space-y-2" aria-labelledby="ward-seats-heading">
        <h2 id="ward-seats-heading" className="font-display text-[21px] font-semibold">
          {t('ward.representatives')}
        </h2>
        <CoverageLine
          coverage={data.coverage}
          locale={locale}
          label={(confirmed, total) => `${confirmed}/${total} ${t('coverage.confirmed')}`}
        />
        <SeatList seats={wardSeats} locale={locale} t={t} localLevelPath={path} />
      </section>

      {localLevelSeats.length === 0 ? null : (
        <section className="space-y-2" aria-labelledby="local-level-seats-heading">
          <h2 id="local-level-seats-heading" className="font-display text-[21px] font-semibold">
            {t('ward.localLevelSeats')}
          </h2>
          {/* Said plainly, because a voter fills these on the same ballot but
              they are not ward officials (docs/02 §4.1). */}
          <p className="text-sm text-muted-foreground">
            {t('ward.localLevelSeatsHelp').replace('{place}', pick(place.name, locale))}
          </p>
          <SeatList seats={localLevelSeats} locale={locale} t={t} localLevelPath={path} />
        </section>
      )}

      <section className="space-y-2" aria-labelledby="ward-office-heading">
        <h2 id="ward-office-heading" className="font-display text-[21px] font-semibold">
          {t('ward.office')}
        </h2>

        {data.ward_office === null ? (
          <StateNotice tone="unverified" title={t('ward.officeUnknown')}>
            {t('ward.officeUnknownHelp')}
          </StateNotice>
        ) : (
          <dl className="rounded-control border border-border bg-muted p-3 text-[15px]">
            <Detail label={t('ward.address')} value={pick(data.ward_office.address, locale)} />
            <Detail
              label={t('ward.phone')}
              value={data.ward_office.phone}
              href={data.ward_office.phone === null ? undefined : `tel:${data.ward_office.phone}`}
            />
            <Detail
              label={t('ward.email')}
              value={data.ward_office.email}
              href={data.ward_office.email === null ? undefined : `mailto:${data.ward_office.email}`}
            />
            <Detail label={t('ward.hours')} value={pick(data.ward_office.office_hours, locale)} />
          </dl>
        )}
      </section>

      <CorrectionNotes
        notes={data.corrections}
        locale={locale}
        title={t('corrections.title')}
        correctedOn={t('corrections.correctedOn')}
      />

      {/*
        What has already been reported here (HW-E11-F02-T03, 09 §5.7).
        Deliberately above the "Report an issue" button: somebody about to
        report a blocked drain should see that three neighbours already have,
        and open that report instead of filing a fourth.

        The newest few only, with the count and a way to the rest. The full
        list is its own page so that paging through it cannot make this one
        dynamic.
      */}
      {!reports.ok || reports.data.meta.total === 0 ? null : (
        <section className="space-y-2" aria-labelledby="ward-issues-heading">
          <h2 id="ward-issues-heading" className="font-display text-[21px] font-semibold">
            {t('ward.issues')}
          </h2>
          <p className="text-sm text-muted-foreground">{t('ward.issuesHelp')}</p>

          <IssueList
            issues={reports.data.data.slice(0, 3)}
            locale={locale}
            copy={Object.fromEntries(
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
            )}
          />

          <p>
            <Link className="underline" href={`/${locale}/ward/${place.slug_path}/${data.ward_number}/issues`}>
              {t('ward.issuesAll', { count: formatNumber(reports.data.meta.total, locale) })}
            </Link>
          </p>
        </section>
      )}

      {/*
        The way into the report flow (HW-E11-F02-T01, 09 §5.5). A link rather
        than a button, and always shown: whether this citizen may report is a
        question about their account, and asking it here would make a cached
        public page depend on who is reading it. The flow itself does the
        gating, and says why.

        What IS said here is what is true of the municipality — paused, or
        saved wards only (12 §12.4 rule 5) — which depends on nobody. It is
        fetched in the browser because this page is cached and a setting
        change revalidates nothing.

        The ward is handed over in the query string so step 1 arrives
        prefilled.
      */}
      <section className="space-y-2 rounded-control border border-border bg-muted p-4">
        <h2 className="font-display text-[19px] font-semibold">{t('ward.reportIssue')}</h2>
        <p className="text-[15px] text-muted-foreground">{t('ward.reportIssueHelp')}</p>
        <ReportAvailability
          slugPath={place.slug_path}
          wardNumber={data.ward_number}
          paused={t('ward.reportPaused')}
          savedWardsOnly={t('ward.reportSavedWardsOnly')}
        />
        <Link
          className="inline-flex h-12 items-center justify-center rounded-control bg-primary px-4 font-medium text-primary-foreground"
          href={`/${locale}/report?at=${place.slug_path}&ward=${data.ward_number}`}
        >
          {t('ward.reportIssue')}
        </Link>
      </section>

      <p>
        <Link className="underline" href={`/${locale}/palika/${place.slug_path}`}>
          {t('ward.backToLocalLevel').replace('{place}', pick(place.name, locale))}
        </Link>
      </p>
    </div>
  );
}

/** A field nobody has filled in is skipped, not shown as an empty row. */
function Detail({
  label,
  value,
  href,
}: {
  label: string;
  value: string | null;
  href?: string;
}) {
  if (value === null || value === '') {
    return null;
  }

  return (
    <div className="border-b border-border py-2 last:border-b-0">
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd className="mt-0.5">{href === undefined ? value : <a className="underline" href={href}>{value}</a>}</dd>
    </div>
  );
}
