'use client';

import Link from 'next/link';
import Script from 'next/script';
import { useState } from 'react';
import type { FormEvent } from 'react';

import { AccountPanel, Field, FormError } from '@/components/account/account-panel';
import type { Copy } from '@/components/account/account-panel';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Locale } from '@/i18n/config';
import { interpret, waitMessage } from '@/lib/account-auth';
import { MAX_MESSAGE, municipalityFromPath, remainingMessage } from '@/lib/corrections';
import { refusalSentence } from '@/lib/refusals';
import { fieldSentences } from '@/lib/validation';

export type MunicipalityChoice = { path: string; label: string };

/**
 * "There is a mistake on this page" (HW-E15-F01-T02; FR-COR-01, FR-COR-02).
 *
 * This form replaces the mailto link the footer carried through v0.1 and
 * v0.2. The difference that matters is not the form: it is that a correction
 * now lands in a municipality's moderation queue with a due date on it,
 * instead of in an inbox somebody may or may not be reading.
 *
 * **Why there is a municipality to choose.** The moderation queue is per
 * municipality (FR-MOD-01), so a correction has to belong to one. Most pages
 * say which in their own URL and the choice is made already; About, the
 * privacy notice and the landing page do not, and on those the reader is
 * asked. That is honest rather than convenient: a correction about "the
 * phone number on the Himal page" is Himal's to fix whichever page the
 * reader happened to be on when they remembered to tell us.
 *
 * **No account needed**, which is the point of the whole feature. The person
 * who notices that a number is wrong is usually the person who rang it, and
 * a sign-in wall is how that correction never arrives. The contact field is
 * optional, and is shown to everybody rather than only to signed-out
 * readers: the API drops it for anybody with an account (docs/05 §8.3), so
 * this form does not have to ask the server who the reader is before it can
 * decide what to draw.
 */
export function CorrectionForm({
  copy,
  locale,
  page,
  municipalities,
  turnstileSiteKey,
}: {
  copy: Copy;
  locale: Locale;
  /** The page being corrected, or null when the reader arrived here directly. */
  page: string | null;
  municipalities: MunicipalityChoice[];
  turnstileSiteKey: string | null;
}) {
  const fromPage = page === null ? null : municipalityFromPath(page);

  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [code, setCode] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const [municipality, setMunicipality] = useState(fromPage ?? '');

  const left = remainingMessage(message);

  function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);

    setBusy(true);
    setError(null);
    setErrors({});

    void (async () => {
      try {
        const response = await fetch(`/api/v1/corrections/${municipality}`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          // Same-origin through the rewrite, so the session cookie rides
          // along for a reader who happens to be signed in — and nothing
          // breaks for one who is not.
          credentials: 'same-origin',
          body: JSON.stringify({
            // The page is what the API resolves the record from. Null means
            // the reader opened this form directly, and the correction is
            // then about the site rather than about a page.
            page_url: page ?? `/${locale}/corrections`,
            message: String(form.get('message') ?? ''),
            suggested_source_url: String(form.get('suggested_source_url') ?? '') || null,
            /*
             * Sent whether or not anybody is signed in, and dropped by the
             * API for a reader who is (docs/05 §8.3: the contact is "only
             * for signed-out correction requests"). Letting the API decide
             * means this form does not need to know, which saves asking the
             * server who the reader is before it can draw a field — and the
             * rule is then enforced in the one place that writes the row.
             */
            reporter_contact: String(form.get('reporter_contact') ?? '') || null,
            // Cloudflare's widget writes into this hidden input itself.
            turnstile_token: String(form.get('cf-turnstile-response') ?? ''),
          }),
        });

        const body: unknown = await response.json().catch(() => null);
        const outcome = interpret(
          response.status,
          body,
          response.headers.get('Retry-After'),
          copy['corrections.failed'],
        );

        if (outcome.kind === 'ok') {
          const data = (outcome.body as { data?: { public_id?: string } } | null)?.data;

          setCode(data?.public_id ?? '');
        } else if (outcome.kind === 'invalid') {
          // Named with the same words the labels above the inputs use.
          setErrors(
            fieldSentences(
              outcome.rules,
              outcome.errors,
              {
                municipality: copy['corrections.municipality'],
                message: copy['corrections.message'],
                suggested_source_url: copy['corrections.source'],
                reporter_contact: copy['corrections.contact'],
              },
              copy,
              locale,
            ),
          );
          setError(refusalSentence(outcome.refusal, copy, locale));
        } else if (outcome.kind === 'throttled') {
          setError(waitMessage(outcome.retryAfterSeconds, copy.wait));
        } else {
          setError(refusalSentence(outcome.refusal, copy, locale));
        }
      } catch {
        setError(copy.offline);
      } finally {
        setBusy(false);
        // A Turnstile token is single-use: a refused submission needs a new
        // one before the next attempt can pass.
        window.turnstile?.reset();
      }
    })();
  }

  if (code !== null) {
    return (
      <AccountPanel title={copy['corrections.sentTitle']}>
        <Alert>
          <AlertDescription>{copy['corrections.sentBody']}</AlertDescription>
        </Alert>

        {/*
          The tracking code. There is nothing to look up with it — a
          correction is not a public record — so it is what a reader quotes
          in an email asking what happened, which is exactly why something
          they cannot otherwise see needs one at all.
        */}
        <p className="mt-4 text-sm text-muted-foreground">{copy['corrections.code']}</p>
        <p className="mt-1 font-mono text-lg tracking-wide" data-testid="correction-code">
          {code}
        </p>

        <p className="mt-4 text-sm">
          <Link href={page ?? `/${locale}`} className="underline underline-offset-4">
            {page === null ? copy['corrections.backHome'] : copy['corrections.backToPage']}
          </Link>
        </p>
      </AccountPanel>
    );
  }

  return (
    <AccountPanel title={copy['corrections.title']} description={copy['corrections.intro']}>
      <FormError message={error} />

      {page === null ? null : (
        <p className="mb-4 text-sm text-muted-foreground">
          {copy['corrections.aboutPage']} <span className="font-mono break-all">{page}</span>
        </p>
      )}

      <form onSubmit={send} className="space-y-4">
        {fromPage === null ? (
          <Field
            label={copy['corrections.municipality']}
            htmlFor="municipality"
            help={copy['corrections.municipalityHelp']}
            error={errors.municipality}
          >
            {/*
              A plain select rather than the shadcn one: this is the only
              control on the page that a reader on a slow connection must be
              able to use before any JavaScript settles, and the native
              control is also the one their phone already knows how to open.
            */}
            <select
              id="municipality"
              name="municipality"
              required
              value={municipality}
              onChange={(event) => setMunicipality(event.target.value)}
              className="flex h-12 w-full rounded-control border border-input bg-card px-3 py-2 text-base text-foreground"
            >
              <option value="">{copy['corrections.municipalityChoose']}</option>
              {municipalities.map((choice) => (
                <option key={choice.path} value={choice.path}>
                  {choice.label}
                </option>
              ))}
            </select>
          </Field>
        ) : null}

        <Field
          label={copy['corrections.message']}
          htmlFor="message"
          help={copy['corrections.messageHelp']}
          error={errors.message}
        >
          {/* The same plain textarea and the same classes the report
              form's description box uses (details-step.tsx): one control
              styled in two places is one that drifts. */}
          <textarea
            id="message"
            name="message"
            required
            rows={6}
            maxLength={MAX_MESSAGE}
            value={message}
            onChange={(event) => setMessage(event.target.value)}
            className="flex min-h-32 w-full rounded-control border border-input bg-card px-3 py-2 text-base text-foreground"
          />
        </Field>

        {/*
          aria-live, so a reader using a screen reader hears the count change
          as they type rather than discovering the limit when the form is
          refused. `polite` because it must not interrupt their own typing.
        */}
        <p className="text-sm text-muted-foreground" aria-live="polite">
          {copy['corrections.remaining'].replaceAll('{count}', String(left))}
        </p>

        <Field
          label={copy['corrections.source']}
          htmlFor="suggested_source_url"
          help={copy['corrections.sourceHelp']}
          error={errors.suggested_source_url}
        >
          <Input id="suggested_source_url" name="suggested_source_url" type="url" inputMode="url" />
        </Field>

        <Field
          label={copy['corrections.contact']}
          htmlFor="reporter_contact"
          help={copy['corrections.contactHelp']}
          error={errors.reporter_contact}
        >
          <Input id="reporter_contact" name="reporter_contact" type="text" autoComplete="email" />
        </Field>

        {turnstileSiteKey === null ? null : (
          <div>
            <div className="cf-turnstile" data-sitekey={turnstileSiteKey} data-language={locale} />
            {errors.turnstile_token === undefined ? null : (
              <p className="text-sm font-medium text-destructive">{errors.turnstile_token}</p>
            )}
          </div>
        )}

        <Button type="submit" disabled={busy || municipality === ''} className="w-full">
          {busy ? copy['corrections.sending'] : copy['corrections.send']}
        </Button>
      </form>

      {turnstileSiteKey === null ? null : (
        <Script src="https://challenges.cloudflare.com/turnstile/v0/api.js" strategy="lazyOnload" />
      )}
    </AccountPanel>
  );
}
