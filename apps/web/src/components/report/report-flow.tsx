'use client';

import dynamic from 'next/dynamic';
import Link from 'next/link';
import Script from 'next/script';
import { useCallback, useEffect, useMemo, useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { Card, CardContent } from '@workspace/ui/components/card';
import { Skeleton } from '@workspace/ui/components/skeleton';
import { Receipt } from '@/components/report/receipt';
import { formatNumber } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import type { LocalLevelSummary } from '@/lib/api';
import { fetchLocalLevelsInBrowser } from '@/lib/local-levels';
import { fetchMe, type Me } from '@/lib/account-auth';
import type { ViewerGate } from '@/lib/viewer-gate';
import { listWards, readList, type SavedWard } from '@/lib/account-wards';
import { ensureCsrfCookie } from '@/lib/fortify';
import { refusalSentence } from '@/lib/refusals';
import { fieldSentences } from '@/lib/validation';
import {
  type Draft,
  EMPTY_DRAFT,
  fill,
  fetchReportForm,
  furthestStep,
  interpretSubmission,
  type Receipt as ReceiptData,
  type ReportForm,
  sendReport,
  type Step,
  STEPS,
  stepComplete,
  submitBody,
  type WardBlock,
  wardBlock,
  type WardChoice,
} from '@/lib/report';

/*
 * The gate is always drawn first, and somebody signed out never gets past it,
 * so the form's controls are not part of the page's first load. All four come
 * from one module on purpose — see steps.ts.
 */
const loadSteps = () => import('@/components/report/steps');
const StepLoading = () => <Skeleton className="h-40 w-full" />;

// The options are repeated because Next reads them at build time and accepts
// only a literal.
const WardStep = dynamic(() => loadSteps().then((steps) => steps.WardStep), {
  ssr: false,
  loading: StepLoading,
});
const CategoryGrid = dynamic(() => loadSteps().then((steps) => steps.CategoryGrid), {
  ssr: false,
  loading: StepLoading,
});
const DetailsStep = dynamic(() => loadSteps().then((steps) => steps.DetailsStep), {
  ssr: false,
  loading: StepLoading,
});
const ReviewStep = dynamic(() => loadSteps().then((steps) => steps.ReviewStep), {
  ssr: false,
  loading: StepLoading,
});

/**
 * Reporting an issue (HW-E11-F02-T01, T02; docs/09 §5.5).
 *
 * Four numbered steps, because it is a real sequence and a citizen on a phone
 * needs to know how much is left. The draft lives in this component and
 * nowhere else: it is never written to storage, because a half-written report
 * about a named person is exactly the thing this project should not leave on
 * a shared phone.
 *
 * The gate comes first. A signed-out visitor is told why, not shown a form
 * that will refuse them at the end (§5.5: "Sign in to report a problem. It
 * keeps spam out and lets you follow your report."), and an unverified
 * address is sent to its inbox rather than to step 1.
 *
 * Nothing here decides what is valid. The bounds, the categories and whether
 * reporting is paused all come from the API, and lib/report.ts turns the
 * answer into what the screen says. A paused municipality is the clearest
 * case: no form is drawn at all.
 */

type Gate =
  | { name: 'loading' }
  | { name: 'signed-out' }
  | { name: 'unverified' }
  | { name: 'ready'; me: Me; saved: SavedWard[] };

/**
 * The municipality list, which arrives after the gate opens
 * (`HW-E11-F02-T04`).
 *
 * Three states rather than an array that may be empty: "still asking", "there
 * are none" and "we could not ask" need three different things on screen, and
 * an empty array says the second when it usually means the third.
 */
type Levels = { name: 'loading' } | { name: 'ready'; rows: LocalLevelSummary[] } | { name: 'failed' };

/** Stable, so the memo below does not re-run on every render. */
const NO_LEVELS: LocalLevelSummary[] = [];

export function ReportFlow({
  copy,
  locale,
  turnstileSiteKey,
  initialWard,
  initialGate,
}: {
  copy: Record<string, string>;
  locale: Locale;
  turnstileSiteKey: string | null;
  /** Prefilled when the flow was opened from a ward page (§5.5). */
  initialWard: { slugPath: string; wardNumber: number } | null;
  /**
   * The gatehouse the server already asked about, so its panel is in the HTML
   * rather than waiting on this bundle (`HW-E11-F02-T05`, `lib/viewer-gate.ts`).
   * `null` means the server did not answer and the effect below starts from
   * nothing, as it always did.
   */
  initialGate: ViewerGate;
}) {
  /*
   * Starting from the server's answer rather than from 'loading' is the whole
   * of `HW-E11-F02-T05`: this component's first render is also the HTML, so a
   * gatehouse named here is painted before the browser has run any of this.
   * The effect below still asks, because the answer can be stale by the time
   * the bundle arrives — someone who signed in in another tab should not be
   * shown a sign-in button — and because a signed-in reader needs the rest of
   * what it fetches anyway.
   */
  const [gate, setGate] = useState<Gate>(
    initialGate === 'signed-out'
      ? { name: 'signed-out' }
      : initialGate === 'unverified'
        ? { name: 'unverified' }
        : { name: 'loading' },
  );
  const [levels, setLevels] = useState<Levels>({ name: 'loading' });
  const [draft, setDraft] = useState<Draft>({ ...EMPTY_DRAFT, language: locale });
  const [step, setStep] = useState<Step>('ward');
  const [form, setForm] = useState<ReportForm | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [receipt, setReceipt] = useState<ReceiptData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [sending, setSending] = useState(false);

  /* Who is signed in, and which wards they have saved. */
  useEffect(() => {
    let live = true;

    void (async () => {
      const me = await fetchMe();

      if (!live) {
        return;
      }

      if (me === null) {
        setGate({ name: 'signed-out' });

        return;
      }

      if (!me.email_verified) {
        setGate({ name: 'unverified' });

        return;
      }

      const response = await listWards();

      if (live) {
        setGate({ name: 'ready', me, saved: response.status === 200 ? readList(response.body).wards : [] });
      }
    })();

    return () => {
      live = false;
    };
  }, []);

  /*
   * The chosen ward decides the form: the categories and the pause are a
   * municipality's own, so they are fetched when the ward is chosen rather
   * than when the page opens.
   */
  const chooseWard = useCallback((ward: WardChoice | null) => {
    setDraft((current) => ({ ...current, ward, category: null }));
    setForm(null);
    setFormError(null);
  }, []);

  useEffect(() => {
    const ward = draft.ward;

    if (ward === null) {
      return;
    }

    let live = true;

    void fetchReportForm(ward.slugPath, ward.wardNumber).then((response) => {
      if (!live) {
        return;
      }

      if (response.status === 200) {
        setForm((response.body as { data: ReportForm }).data);
      } else {
        setFormError(response.status === 404 ? copy['ward.notOpen'] : copy.formFailed);
      }
    });

    return () => {
      live = false;
    };
  }, [draft.ward, copy]);

  /*
   * The municipality list, asked for only once the gate has opened.
   *
   * Deliberately not fetched alongside fetchMe above: running both at once
   * would be quicker for a reporter, and would also send all 753 rows to
   * every visitor who is about to be shown the sign-in gate, which is the
   * thing HW-E11-F02-T04 set out to stop.
   */
  useEffect(() => {
    if (gate.name !== 'ready') {
      return;
    }

    let live = true;

    void (async () => {
      const rows = await fetchLocalLevelsInBrowser();

      if (live) {
        setLevels(rows === null ? { name: 'failed' } : { name: 'ready', rows });
      }
    })();

    return () => {
      live = false;
    };
  }, [gate.name]);

  const rows = levels.name === 'ready' ? levels.rows : NO_LEVELS;

  /* A ward page sends the citizen here with the place already decided. */
  const prefilled = useMemo(() => {
    if (initialWard === null) {
      return null;
    }

    const level = rows.find((candidate) => candidate.slug_path === initialWard.slugPath);

    return level === undefined
      ? null
      : { slugPath: initialWard.slugPath, wardNumber: initialWard.wardNumber, localLevelName: level.name };
  }, [initialWard, rows]);

  useEffect(() => {
    if (prefilled !== null && gate.name === 'ready') {
      // eslint-disable-next-line react-hooks/set-state-in-effect -- the state is set after an await, not synchronously; see docs/14 §7
      chooseWard(prefilled);
    }
  }, [prefilled, gate.name, chooseWard]);

  const limits = form?.limits ?? null;

  /*
   * Whether this municipality's reporting scope allows a report about the
   * chosen ward (12 §12.4). Decided here, from the rule the form sent and
   * the saved wards the account already gave us, so step 1 can say no before
   * anything is written — §12.4 rule 5. The server decides for real; this
   * only decides what the screen draws, and the submission path handles the
   * case where the two disagree because the rule changed mid-draft.
   */
  const blocked: WardBlock | null = useMemo(
    () =>
      draft.ward === null || gate.name !== 'ready'
        ? null
        : wardBlock(draft.ward, gate.saved, form?.reporting ?? null),
    [draft.ward, gate, form],
  );

  const furthest = limits === null || blocked !== null ? 'ward' : furthestStep(draft, limits);

  async function submit(turnstileToken: string | null) {
    const ward = draft.ward;

    if (ward === null) {
      return;
    }

    setSending(true);
    setError(null);
    setFieldErrors({});

    try {
      await ensureCsrfCookie();

      const response = await sendReport(ward.slugPath, ward.wardNumber, submitBody(draft, turnstileToken));
      const outcome = interpretSubmission(response.status, response.body, copy.failed);

      switch (outcome.kind) {
        case 'sent':
          setReceipt(outcome.receipt);
          break;
        case 'paused':
          setForm((current) => (current === null ? current : { ...current, submissions_paused: true }));
          break;
        case 'not-verified':
          setGate({ name: 'unverified' });
          break;
        case 'signed-out':
          setGate({ name: 'signed-out' });
          break;
        case 'out-of-scope':
          /*
           * The flow blocks this at step 1, so arriving here means the rule
           * changed while the citizen was writing. Send them back to the
           * step that now refuses — with the draft intact, because losing
           * somebody's words to a setting somebody else changed would be the
           * worst possible way to enforce it.
           */
          setError(copy['scope.changed']);
          setStep('ward');
          break;
        case 'invalid':
          // Named with the same words the labels on step 3 use.
          setFieldErrors(
            fieldSentences(
              outcome.rules,
              outcome.errors,
              {
                title: copy['details.titleLabel'],
                description: copy['details.descriptionLabel'],
                media_ids: copy['details.photosLabel'],
              },
              copy,
              locale,
            ),
          );
          setError(outcome.message);
          // The offending field is back on step 3, and sitting on the review
          // screen with an error about a field that is not on it is a dead end.
          setStep('details');
          break;
        default:
          /*
           * A rate limit or a refusal this flow has no screen of its own for.
           * The sentence is written here, from the refusal's code and
           * numbers, rather than taken from the API's English `detail`
           * (`D-106`): this is a Nepali form, and it was showing English.
           */
          setError(refusalSentence(outcome.refusal, copy, locale));
      }
    } catch {
      setError(copy.offline);
    } finally {
      setSending(false);
      // A Turnstile token is single-use: a refused submission needs a new one.
      window.turnstile?.reset();
    }
  }

  if (gate.name === 'loading') {
    return (
      <div className="space-y-3" aria-busy="true">
        <Skeleton className="h-8 w-56" />
        <Skeleton className="h-48 w-full" />
      </div>
    );
  }

  if (gate.name === 'signed-out') {
    /*
     * The citizen's own address travels with them, `?at=…&ward=…` included,
     * so signing in puts them back on the step they were on rather than on
     * the sign-in page wondering what happened to the drain they came to
     * report (T01: "returns to the flow"). Rebuilt from `initialWard` rather
     * than read with useSearchParams, which would make this page render on
     * the client and need a Suspense boundary around it — for a query string
     * the server already parsed. Registering does not return here: a new
     * account has to verify its email first, and that journey goes through a
     * link in a message rather than back through this tab.
     */
    const back =
      initialWard === null
        ? `/${locale}/report`
        : `/${locale}/report?at=${initialWard.slugPath}&ward=${initialWard.wardNumber}`;

    return (
      <Gatehouse title={copy['gate.title']} body={copy['gate.intro']}>
        <Button asChild>
          <Link href={`/${locale}/account/sign-in?next=${encodeURIComponent(back)}`}>
            {copy['gate.signIn']}
          </Link>
        </Button>
        <Button asChild variant="outline">
          <Link href={`/${locale}/account/register`}>{copy['gate.register']}</Link>
        </Button>
      </Gatehouse>
    );
  }

  if (gate.name === 'unverified') {
    return (
      <Gatehouse title={copy['verify.title']} body={copy['verify.intro']}>
        <Button asChild>
          <Link href={`/${locale}/account/verify`}>{copy['verify.link']}</Link>
        </Button>
      </Gatehouse>
    );
  }

  if (receipt !== null) {
    return (
      <Receipt
        receipt={receipt}
        copy={copy}
        locale={locale}
        onAnother={() => {
          setReceipt(null);
          setDraft({ ...EMPTY_DRAFT, language: locale, ward: draft.ward });
          setStep('category');
        }}
      />
    );
  }

  // §5.5: a paused municipality shows no form at all.
  if (form?.submissions_paused === true) {
    return (
      <Gatehouse title={copy['paused.title']} body={copy['paused.body']}>
        <Button asChild variant="outline">
          <Link href={`/${locale}`}>{copy['receipt.myReports']}</Link>
        </Button>
      </Gatehouse>
    );
  }

  const index = STEPS.indexOf(step);

  return (
    <div className="space-y-5">
      <header className="space-y-1">
        <h1 className="font-display text-[26px] font-bold">{copy.title}</h1>
        <p className="text-sm text-muted-foreground">
          {fill(copy.stepCount, { current: formatNumber(index + 1, locale), total: formatNumber(STEPS.length, locale) })}
          {' · '}
          {copy.intro}
        </p>
      </header>

      {error === null ? null : (
        <Alert variant="destructive">
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}

      {formError === null ? null : (
        <Alert>
          <AlertDescription>{formError}</AlertDescription>
        </Alert>
      )}

      <Card>
        <CardContent className="space-y-4">
          {step === 'ward' && levels.name === 'loading' ? (
            <div className="space-y-3" aria-busy="true">
              <Skeleton className="h-5 w-40" />
              <Skeleton className="h-10 w-full" />
            </div>
          ) : null}

          {/*
           * The list did not arrive, so there is no picker to show. The same
           * two sentences the home page uses for the same cause: the facts are
           * fine, we could not reach them (§17).
           */}
          {step === 'ward' && levels.name === 'failed' ? (
            <Alert>
              <AlertDescription>
                <strong className="block">{copy['error.unavailable']}</strong>
                {copy['error.unavailableHelp']}
              </AlertDescription>
            </Alert>
          ) : null}

          {step === 'ward' && levels.name === 'ready' ? (
            <WardStep
              copy={copy}
              locale={locale}
              localLevels={levels.rows}
              saved={gate.saved}
              draft={draft}
              limits={limits}
              reporting={form?.reporting ?? null}
              blocked={blocked}
              onChoose={chooseWard}
              onLocation={(location) => setDraft((current) => ({ ...current, location }))}
            />
          ) : null}

          {step === 'category' ? (
            form === null ? (
              <Skeleton className="h-40 w-full" />
            ) : (
              <CategoryGrid
                copy={copy}
                locale={locale}
                categories={form.categories}
                chosen={draft.category}
                onChoose={(category) => {
                  setDraft((current) => ({ ...current, category }));
                  setStep('details');
                }}
              />
            )
          ) : null}

          {step === 'details' && limits !== null ? (
            <DetailsStep
              copy={copy}
              locale={locale}
              draft={draft}
              limits={limits}
              fieldErrors={fieldErrors}
              onChange={(change) => setDraft((current) => ({ ...current, ...change }))}
              onPhotos={(update) => setDraft((current) => ({ ...current, photos: update(current.photos) }))}
            />
          ) : null}

          {step === 'review' && form !== null ? (
            <ReviewStep
              copy={copy}
              locale={locale}
              draft={draft}
              form={form}
              sending={sending}
              turnstileSiteKey={turnstileSiteKey}
              onEdit={setStep}
              onSend={submit}
            />
          ) : null}
        </CardContent>
      </Card>

      <div className="flex items-center justify-between gap-3">
        <Button
          type="button"
          variant="outline"
          disabled={index === 0 || sending}
          onClick={() => setStep(STEPS[index - 1] ?? 'ward')}
        >
          {copy.back}
        </Button>

        {step === 'review' ? (
          <span />
        ) : (
          <Button
            type="button"
            disabled={limits === null || !stepComplete(step, draft, limits) || STEPS.indexOf(furthest) <= index}
            onClick={() => setStep(STEPS[index + 1] ?? 'review')}
          >
            {copy.next}
          </Button>
        )}
      </div>

      {turnstileSiteKey === null ? null : (
        <Script src="https://challenges.cloudflare.com/turnstile/v0/api.js" strategy="lazyOnload" />
      )}
    </div>
  );
}

/** A screen that is not the form: the gate, the inbox, the pause. */
function Gatehouse({ title, body, children }: { title: string; body: string; children: React.ReactNode }) {
  return (
    <Card className="mx-auto w-full max-w-md">
      <CardContent className="space-y-4">
        <Alert>
          {/* The gate replaces the whole form, h1 and all — a citizen who is
              signed out, or whose municipality has paused reports, sees only
              this. Without the heading the screen announced nothing. */}
          <AlertTitle asChild>
            <h1>{title}</h1>
          </AlertTitle>
          <AlertDescription>{body}</AlertDescription>
        </Alert>
        <div className="flex flex-wrap gap-2">{children}</div>
      </CardContent>
    </Card>
  );
}
