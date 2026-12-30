'use client';

import { ArrowLeft, CircleAlert, Clock, ExternalLink } from 'lucide-react';
import Link from 'next/link';
import { useEffect, useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Badge } from '@workspace/ui/components/badge';
import { Button } from '@workspace/ui/components/button';
import { AppealForm } from '@/components/account/appeal-form';
import { AccountPanel, FormError } from '@/components/account/account-panel';
import type { Copy } from '@/components/account/account-panel';
import { iconFor } from '@/components/civic/category-icon';
import { IssueTimeline } from '@/components/civic/issue-timeline';
import { PendingPhotographs } from '@/components/civic/photographs';
import { StatusBadge } from '@/components/civic/status-badge';
import { formatNumber } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import { interpret, waitMessage } from '@/lib/account-auth';
import { pick } from '@/lib/api';
import { relativeTime } from '@/lib/issues';
import { myPhotographUrl } from '@/lib/photographs';
import {
  appealStage,
  getMyReport,
  moderationLabel,
  publicPath,
  refusalReason,
  reportStage,
  type MyReportDetail,
} from '@/lib/my-reports';
import { refusalSentence } from '@/lib/refusals';

/**
 * One of the citizen's own reports in full (HW-E30-F03-T02; 12 §14).
 *
 * This is the only screen on the site that shows a person the text of a
 * report the public cannot see — their own, before review, or after a
 * refusal. It exists because the alternative is a tracking code that answers
 * 404 for three days and then starts working, which reads as the report
 * having been lost.
 *
 * Three states, three different things to say:
 *
 *  - waiting: what you wrote, and that it has not been looked at yet.
 *  - published: the same, plus the public timeline and a link to the page
 *    anyone else sees.
 *  - refused: the same, plus why, in plain language from a reason code —
 *    never the moderator's own note, which the API does not send — and the
 *    one appeal (HW-E15-F02-T03), or what became of it.
 *
 * A 404 here means the code is not one of this account's, which is also the
 * answer for somebody else's code. The screen says so in those terms rather
 * than "not found", because the person reading it has a receipt in their hand.
 */
export function MyReport({
  code,
  copy,
  locale,
}: {
  code: string;
  copy: Copy;
  locale: Locale;
}) {
  const [report, setReport] = useState<MyReportDetail | null>(null);
  const [missing, setMissing] = useState(false);
  const [signedOut, setSignedOut] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;

    async function load() {
      try {
        const response = await getMyReport(code);

        if (cancelled) {
          return;
        }

        if (response.status === 401) {
          setSignedOut(true);

          return;
        }

        if (response.status === 404) {
          setMissing(true);

          return;
        }

        const outcome = interpret(response.status, response.body, response.retryAfter, copy.offline);

        if (outcome.kind === 'ok') {
          setReport(((outcome.body ?? {}) as { data?: MyReportDetail }).data ?? null);
          setError(null);
        } else if (outcome.kind === 'throttled') {
          // This is a read, so there is nothing to retry differently: say
          // what the wait is in the same words every other screen uses.
          setError(waitMessage(outcome.retryAfterSeconds, copy.wait));
        } else {
          setError(refusalSentence(outcome.refusal, copy, locale) || copy.offline);
        }
      } catch {
        if (!cancelled) {
          setError(copy.offline);
        }
      }
    }

    void load();

    return () => {
      cancelled = true;
    };
  }, [code, copy, locale]);

  const back = (
    <p>
      <Link
        href={`/${locale}/account/reports`}
        className="inline-flex items-center gap-1 underline underline-offset-4"
      >
        <ArrowLeft aria-hidden="true" className="size-4" />
        {copy['reports.backToList']}
      </Link>
    </p>
  );

  if (signedOut) {
    return (
      <AccountPanel title={copy['reports.one.title']}>
        <Alert>
          <AlertDescription>{copy['reports.signedOut']}</AlertDescription>
        </Alert>
        <p className="mt-4">
          <Link
            href={`/${locale}/account/sign-in?next=${encodeURIComponent(`/${locale}/account/reports/${code}`)}`}
            className="underline underline-offset-4"
          >
            {copy['signIn.title']}
          </Link>
        </p>
      </AccountPanel>
    );
  }

  if (missing) {
    return (
      <AccountPanel title={copy['reports.one.title']}>
        <Alert>
          <AlertDescription>{copy['reports.one.missing']}</AlertDescription>
        </Alert>
        <div className="mt-4">{back}</div>
      </AccountPanel>
    );
  }

  if (report === null) {
    return (
      <AccountPanel title={copy['reports.one.title']}>
        <FormError message={error} />
        {error === null ? <p className="text-muted-foreground">{copy.working}</p> : back}
      </AccountPanel>
    );
  }

  const stage = reportStage(report);
  const appealed = appealStage(report);
  const place = publicPath(report, locale);
  const categoryLabel = pick(report.category.label, locale);
  const CategoryIcon = iconFor(report.category.icon);

  return (
    <div className="mx-auto w-full max-w-2xl space-y-4">
      <AccountPanel title={copy['reports.one.title']}>
        <div className="space-y-5">
          <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-2">
              <Badge variant="outline" lang={locale}>
                {/* eslint-disable-next-line react-hooks/static-components -- iconFor is a table lookup returning a stable reference, not a new component; see docs/14 §7 */}
                {CategoryIcon === null ? null : <CategoryIcon aria-hidden="true" />}
                {categoryLabel === '' ? report.category.key : categoryLabel}
              </Badge>
              {stage === 'published' ? (
                <StatusBadge status={report.lifecycle_status} copy={copy} locale={locale} />
              ) : (
                <Badge variant={stage === 'refused' ? 'destructive' : 'unverified'} lang={locale}>
                  {stage === 'refused' ? (
                    <CircleAlert aria-hidden="true" />
                  ) : (
                    <Clock aria-hidden="true" />
                  )}
                  {moderationLabel(report.moderation_state, copy)}
                </Badge>
              )}
            </div>

            <h2
              className="font-display text-xl"
              lang={report.language === 'other' ? undefined : report.language}
            >
              {report.title}
            </h2>

            <p className="text-sm text-muted-foreground">
              {report.ward.number === null
                ? null
                : `${copy['reports.ward'].replace('{number}', formatNumber(report.ward.number, locale))} · `}
              {pick(report.local_level.name, locale)} ·{' '}
              <time dateTime={report.submitted_at}>{relativeTime(report.submitted_at, locale)}</time>
            </p>
          </div>

          <p
            className="whitespace-pre-line"
            lang={report.language === 'other' ? undefined : report.language}
          >
            {report.description}
          </p>

          {report.location_text === null || report.location_text.trim() === '' ? null : (
            <div>
              <p className="text-sm font-medium">{copy['reports.one.where']}</p>
              <p className="text-muted-foreground">{report.location_text}</p>
            </div>
          )}

          <div className="space-y-1.5">
            <p className="text-sm font-medium">{copy['receipt.code']}</p>
            <p
              className="rounded-control border border-border bg-muted p-3 text-center font-mono"
              dir="ltr"
            >
              {report.public_id}
            </p>
          </div>

          {stage === 'waiting' ? (
            <Alert>
              <AlertTitle>
                {appealed === 'waiting' ? copy['reports.appeal.waitingTitle'] : copy['reports.one.waitingTitle']}
              </AlertTitle>
              <AlertDescription>
                {appealed === 'waiting' ? copy['reports.appeal.waitingBody'] : copy['reports.one.waitingBody']}
              </AlertDescription>
            </Alert>
          ) : null}

          {stage === 'refused' ? (
            <Alert variant="destructive">
              <AlertTitle>{copy['reports.one.refusedTitle']}</AlertTitle>
              <AlertDescription>
                {refusalReason(report.refusal, copy)}
                {appealed === 'refused' ? (
                  <>
                    <br />
                    {copy['reports.appeal.refusedAgain']}
                  </>
                ) : null}
              </AlertDescription>
            </Alert>
          ) : null}

          {report.can_appeal ? (
            <AppealForm code={report.public_id} copy={copy} locale={locale} onAppealed={setReport} />
          ) : null}

          {appealed === null || report.appeal === null ? null : (
            <div>
              <p className="text-sm font-medium">{copy['reports.appeal.yours']}</p>
              <p className="whitespace-pre-line text-muted-foreground">{report.appeal.message}</p>
            </div>
          )}

          {place === null ? null : (
            <Button asChild variant="outline">
              <Link href={place}>
                {copy['reports.one.viewPublic']}
                <ExternalLink aria-hidden="true" />
              </Link>
            </Button>
          )}

          {report.timeline.length === 0 ? null : (
            <div className="space-y-2">
              <h3 className="font-display text-lg">{copy['reports.one.timeline']}</h3>
              <IssueTimeline timeline={report.timeline} locale={locale} copy={copy} />
            </div>
          )}

          {/*
           * Their own photographs, whatever state each is in (HW-E12). The
           * bytes come from a route under this report's own address, which
           * re-checks on every request that the session is the reporter's —
           * so these show here while the public page still has none.
           */}
          {report.photographs.length === 0 ? null : (
            <div className="space-y-2">
              <h3 className="font-display text-lg">{copy['reports.one.photographs']}</h3>
              <PendingPhotographs
                photographs={report.photographs}
                copy={{
                  alt: copy['reports.one.photographAlt'],
                  processing: copy['reports.one.photoProcessing'],
                  failed: copy['reports.one.photoFailed'],
                }}
                urlFor={(mediaId) => myPhotographUrl(report.public_id, mediaId)}
              />
            </div>
          )}
        </div>
      </AccountPanel>

      {back}
    </div>
  );
}
