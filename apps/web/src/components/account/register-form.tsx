'use client';

import Link from 'next/link';
import Script from 'next/script';
import { useState } from 'react';
import type { FormEvent } from 'react';

import { Alert, AlertDescription } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { FieldLegend, FieldSet } from '@workspace/ui/components/field';
import { Input } from '@workspace/ui/components/input';
import { Label } from '@workspace/ui/components/label';
import { RadioGroup, RadioGroupItem } from '@workspace/ui/components/radio-group';
import { AccountPanel, FormError, PasswordField } from '@/components/account/account-panel';
import { FormField } from '@/components/form/form-field';
import type { Copy } from '@/components/account/account-panel';
import { LOCALES } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import { ensureCsrfCookie, fortifyRequest, interpret, waitMessage } from '@/lib/account-auth';
import { refusalSentence } from '@/lib/refusals';
import { fieldSentences } from '@/lib/validation';

/*
 * The one place a script appears outside its own page: an English reader
 * still picks "नेपाली" by its own name. font-incidental renders it with the
 * device's Devanagari rather than downloading 370 KB of webfont for six
 * glyphs (`D-109`, globals.css).
 */
const LANGUAGE_NAMES: Record<Locale, string> = { ne: 'नेपाली', en: 'English' };

/**
 * Create an account (HW-E30-F01-T03; docs/09 §5.6).
 *
 * The API answers a taken address exactly as it answers a free one, so this
 * screen must too: success means "we have sent a link", never "your account
 * is ready". Saying more here would undo the whole point of the endpoint
 * (see RegisterController in the API).
 *
 * Nobody is signed in by registering, for the same reason, so the screen
 * after this one is "check your inbox" and not a dashboard.
 */
export function RegisterForm({
  copy,
  locale,
  turnstileSiteKey,
}: {
  copy: Copy;
  locale: Locale;
  turnstileSiteKey: string | null;
}) {
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [sent, setSent] = useState(false);
  const [busy, setBusy] = useState(false);

  function register(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);

    setBusy(true);
    setError(null);
    setErrors({});

    void (async () => {
      try {
        await ensureCsrfCookie();

        const response = await fortifyRequest('POST', '/register', {
          display_name: String(form.get('display_name') ?? ''),
          email: String(form.get('email') ?? ''),
          password: String(form.get('password') ?? ''),
          password_confirmation: String(form.get('password_confirmation') ?? ''),
          preferred_locale: String(form.get('preferred_locale') ?? locale),
          // Cloudflare's widget writes into this hidden input itself.
          turnstile_token: String(form.get('cf-turnstile-response') ?? ''),
        });
        const outcome = interpret(response.status, response.body, response.retryAfter, copy['register.failed']);

        if (outcome.kind === 'ok') {
          setSent(true);
        } else if (outcome.kind === 'invalid') {
          /*
           * The labels, not a second catalogue of field names: the sentence
           * under an input should name it with the same word printed above it.
           */
          setErrors(
            fieldSentences(
              outcome.rules,
              outcome.errors,
              {
                display_name: copy['register.displayName'],
                email: copy.email,
                password: copy.password,
                password_confirmation: copy.passwordConfirm,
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

  if (sent) {
    return (
      <AccountPanel title={copy['verify.title']}>
        <Alert>
          <AlertDescription>{copy['verify.sent']}</AlertDescription>
        </Alert>
        <p className="mt-4 text-sm text-muted-foreground">{copy['verify.why']}</p>
        <p className="mt-4 text-sm">
          <Link href={`/${locale}/account/verify`} className="underline underline-offset-4">
            {copy['verify.resend']}
          </Link>
        </p>
      </AccountPanel>
    );
  }

  return (
    <AccountPanel title={copy['register.title']} description={copy['register.intro']}>
      <FormError message={error} />

      <form onSubmit={register} className="space-y-4">
        <FormField
          label={copy['register.displayName']}
          htmlFor="display_name"
          help={copy['register.displayNameHelp']}
          error={errors.display_name}
        >
          <Input id="display_name" name="display_name" autoComplete="name" maxLength={60} required />
        </FormField>

        <FormField label={copy.email} htmlFor="email" error={errors.email}>
          <Input id="email" name="email" type="email" autoComplete="email" required />
        </FormField>

        <PasswordField
          label={copy.password}
          name="password"
          copy={copy}
          help={copy.passwordHelp}
          error={errors.password}
          autoComplete="new-password"
        />

        <PasswordField
          label={copy.passwordConfirm}
          name="password_confirmation"
          copy={copy}
          autoComplete="new-password"
        />

        <FieldSet>
          <FieldLegend id="language-legend">{copy['register.language']}</FieldLegend>
          <RadioGroup
            name="preferred_locale"
            aria-labelledby="language-legend"
            defaultValue={locale}
            className="flex gap-4"
          >
            {LOCALES.map((option) => (
              <Label key={option} className="text-base font-normal">
                <RadioGroupItem value={option} />
                <span lang={option} className="font-incidental">
                  {LANGUAGE_NAMES[option]}
                </span>
              </Label>
            ))}
          </RadioGroup>
        </FieldSet>

        {turnstileSiteKey === null ? null : (
          <div className="space-y-1.5">
            <div className="cf-turnstile" data-sitekey={turnstileSiteKey} data-language={locale} />
            {errors.turnstile_token === undefined ? null : (
              <p className="text-sm font-medium text-destructive">{errors.turnstile_token}</p>
            )}
          </div>
        )}

        <Button type="submit" className="w-full" disabled={busy}>
          {busy ? copy.working : copy['register.submit']}
        </Button>
      </form>

      <div className="mt-4 space-y-2 text-sm">
        <p>
          <Link href={`/${locale}/privacy`} className="underline underline-offset-4">
            {copy['register.privacy']}
          </Link>
        </p>
        <p className="text-muted-foreground">
          {copy['register.haveAccount']}{' '}
          <Link href={`/${locale}/account/sign-in`} className="text-foreground underline underline-offset-4">
            {copy['signIn.title']}
          </Link>
        </p>
      </div>

      {/*
        Loaded only when the deployment has a key, so a local machine and CI —
        which have none — do not wait on a third party to render a form.
      */}
      {turnstileSiteKey === null ? null : (
        <Script src="https://challenges.cloudflare.com/turnstile/v0/api.js" strategy="lazyOnload" />
      )}
    </AccountPanel>
  );
}
