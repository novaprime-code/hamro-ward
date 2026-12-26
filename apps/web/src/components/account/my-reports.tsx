'use client';

import { ChevronLeft, ChevronRight, Clock, FileText } from 'lucide-react';
import Link from 'next/link';
import { useCallback, useEffect, useState } from 'react';

import { Alert, AlertDescription } from '@workspace/ui/components/alert';
import { Badge } from '@workspace/ui/components/badge';
import { Button } from '@workspace/ui/components/button';
import { Card, CardContent } from '@workspace/ui/components/card';
import { AccountPanel, FormError } from '@/components/account/account-panel';
import type { Copy } from '@/components/account/account-panel';
import { StatusBadge } from '@/components/civic/status-badge';
import { formatNumber } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import { interpret, waitMessage } from '@/lib/account-auth';
import { relativeTime } from '@/lib/issues';
import { refusalSentence } from '@/lib/refusals';
import {
  groupByPlace,
  listMyReports,
  moderationLabel,
  readMyReports,
  reportStage,
  type MyReport,
} from '@/lib/my-reports';

/**
 * My reports (HW-E30-F03-T02; 09 §5.5, 12 §14).
 *
 * Everything a citizen filed, wherever they filed it, grouped by
 * municipality. The grouping is the reason this screen exists at all rather
 * than being a list on each ward page: one account reports across
 * municipalities by design, and the question it answers is "what happened to
 * the things I reported", not "what is happening in one ward".
 *
 * Three shapes of row, and they are genuinely different things to a person:
 * waiting on review, published, refused. A refused report is still listed —
 * hiding it would leave somebody wondering whether their report was ever
 * received — and its reason is one tap away on its own page.
 */
export function MyReports({ copy, locale }: { copy: Copy; locale: Locale }) {
  const [reports, setReports] = useState<MyReport[] | null>(null);
  const [total, setTotal] = useState(0);
  const [perPage, setPerPage] = useState(25);
  const [page, setPage] = useState(1);
  const [signedOut, setSignedOut] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(
    async (wanted: number) => {
      try {
        const response = await listMyReports(wanted);

        if (response.status === 401) {
          setSignedOut(true);

          return;
        }

        const outcome = interpret(response.status, response.body, response.retryAfter, copy.offline);

        if (outcome.kind === 'ok') {
          const list = readMyReports(outcome.body);
          setReports(list.reports);
          setTotal(list.total);
          setPerPage(list.perPage);
          setPage(list.page);
          setError(null);
        } else if (outcome.kind === 'throttled') {
          setError(waitMessage(outcome.retryAfterSeconds, copy.wait));
        } else {
          setError(refusalSentence(outcome.refusal, copy, locale));
        }
      } catch {
        setError(copy.offline);
      }
    },
    [copy, locale],
  );

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the state is set after an await, not synchronously; see docs/14 §7
    void load(1);
  }, [load]);

  if (signedOut) {
    return (
      <AccountPanel title={copy['reports.title']}>
        <Alert>
          <AlertDescription>{copy['reports.signedOut']}</AlertDescription>
        </Alert>
        <p className="mt-4">
          <Link
            href={`/${locale}/account/sign-in?next=${encodeURIComponent(`/${locale}/account/reports`)}`}
            className="underline underline-offset-4"
          >
            {copy['signIn.title']}
          </Link>
        </p>
      </AccountPanel>
    );
  }

  const groups = reports === null ? [] : groupByPlace(reports, locale, copy['reports.unknownPlace']);
  const lastPage = Math.max(1, Math.ceil(total / perPage));

  return (
    <div className="mx-auto w-full max-w-2xl space-y-4">
      <AccountPanel title={copy['reports.title']} description={copy['reports.intro']}>
        <FormError message={error} />

        {reports === null ? (
          <p className="text-muted-foreground">{copy.working}</p>
        ) : reports.length === 0 ? (
          <Empty copy={copy} locale={locale} />
        ) : (
          <div className="space-y-6">
            {groups.map((group) => (
              <section key={group.key} aria-labelledby={`place-${group.key}`}>
                <h3
                  id={`place-${group.key}`}
                  className="mb-2 font-display text-lg"
                  // The municipality's name is in one language whichever
                  // language the page is in, so it is marked as such.
                  lang={locale}
                >
                  {group.localLevel}
                </h3>
                <ul className="space-y-2">
                  {group.reports.map((report) => (
                    <li key={report.public_id}>
                      <ReportRow report={report} copy={copy} locale={locale} />
                    </li>
                  ))}
                </ul>
              </section>
            ))}
          </div>
        )}
      </AccountPanel>

      {lastPage > 1 ? (
        <nav className="flex items-center justify-between gap-2" aria-label={copy['reports.pages']}>
          <Button
            type="button"
            variant="outline"
            disabled={page <= 1}
            onClick={() => void load(page - 1)}
          >
            <ChevronLeft aria-hidden="true" />
            {copy['reports.previous']}
          </Button>
          <p className="text-sm text-muted-foreground">
            {copy['reports.pageOf']
              .replace('{page}', formatNumber(page, locale))
              .replace('{pages}', formatNumber(lastPage, locale))}
          </p>
          <Button
            type="button"
            variant="outline"
            disabled={page >= lastPage}
            onClick={() => void load(page + 1)}
          >
            {copy['reports.next']}
            <ChevronRight aria-hidden="true" />
          </Button>
        </nav>
      ) : null}
    </div>
  );
}

/**
 * One report. The whole row is the link to its own page, because a row with
 * one small link in it is a row that is hard to tap.
 */
function ReportRow({
  report,
  copy,
  locale,
}: {
  report: MyReport;
  copy: Copy;
  locale: Locale;
}) {
  const stage = reportStage(report);

  return (
    <Card asChild>
      <Link
        href={`/${locale}/account/reports/${report.public_id}`}
        className="block transition-colors hover:bg-muted/50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
      >
        <CardContent className="space-y-2">
          <div className="flex flex-wrap items-start justify-between gap-2">
            {/*
              The reporter's own words, in the language they wrote them in —
              which need not be the language of this page.
            */}
            <p className="font-medium" lang={report.language === 'other' ? undefined : report.language}>
              {report.title}
            </p>
            {stage === 'published' ? (
              <StatusBadge status={report.lifecycle_status} copy={copy} locale={locale} />
            ) : (
              /*
                Waiting and refused are moderation states, not lifecycle
                states, so they do not get a StatusBadge: a refused report has
                no public timeline to be at a stage of. Icon and word
                together, as everywhere (NFR-ACC-01).
              */
              <Badge variant={stage === 'refused' ? 'destructive' : 'unverified'} lang={locale}>
                {stage === 'refused' ? (
                  <FileText aria-hidden="true" />
                ) : (
                  <Clock aria-hidden="true" />
                )}
                {moderationLabel(report.moderation_state, copy)}
              </Badge>
            )}
          </div>

          <p className="text-sm text-muted-foreground">
            {report.ward.number === null
              ? null
              : `${copy['reports.ward'].replace('{number}', formatNumber(report.ward.number, locale))} · `}
            <time dateTime={report.submitted_at}>{relativeTime(report.submitted_at, locale)}</time>
          </p>

          {/* Latin and left-to-right in both languages: the code is typed back in. */}
          <p className="font-mono text-xs text-muted-foreground" dir="ltr">
            {report.public_id}
          </p>
        </CardContent>
      </Link>
    </Card>
  );
}

/**
 * Nothing reported yet — which, on this screen, is an invitation rather than
 * an error (HW-E30-F03-T02: "empty state invites a first report").
 */
function Empty({ copy, locale }: { copy: Copy; locale: Locale }) {
  return (
    <div className="space-y-4 py-2 text-center">
      <p className="text-muted-foreground">{copy['reports.empty']}</p>
      <Button asChild>
        <Link href={`/${locale}/report`}>{copy['reports.emptyAction']}</Link>
      </Button>
    </div>
  );
}
