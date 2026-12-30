'use client';

import { useState } from 'react';
import type { FormEvent } from 'react';

import { Alert, AlertDescription } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { FieldError, FieldLegend, FieldSet } from '@workspace/ui/components/field';
import { Label } from '@workspace/ui/components/label';
import { RadioGroup, RadioGroupItem } from '@workspace/ui/components/radio-group';
import { Textarea } from '@workspace/ui/components/textarea';
import { FormField } from '@/components/form/form-field';
import { Turnstile } from '@/components/form/turnstile';
import { formatNumber, type Locale } from '@/i18n/config';
import { FLAG_REASONS, flagNeedsDetails, type FlagReason, MAX_FLAG_DETAILS, sendReaderAction } from '@/lib/reader-actions';
import { refusalSentence } from '@/lib/refusals';
import { fieldSentences } from '@/lib/validation';

/**
 * "This report should not be public", with a reason (HW-E11-F03-T02).
 *
 * It says up front that a moderator decides and that the report stays up
 * until then: a reader who expects it to vanish will think the form broke.
 */
export function FlagForm({
  code,
  locale,
  copy,
  turnstileSiteKey,
}: {
  code: string;
  locale: Locale;
  copy: Record<string, string>;
  turnstileSiteKey: string | null;
}) {
  const [reason, setReason] = useState<FlagReason | null>(null);
  const [details, setDetails] = useState('');
  const [token, setToken] = useState<string | null>(null);
  // A token is single-use: each attempt that fails draws a new widget.
  const [attempt, setAttempt] = useState(0);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [reviewHours, setReviewHours] = useState<number | null>(null);

  const detailsRequired = flagNeedsDetails(reason);

  async function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);

    const missing: Record<string, string> = {
      ...(reason === null ? { reason: copy['issue.flag.chooseReason'] } : {}),
      ...(detailsRequired && details.trim() === '' ? { details: copy['issue.flag.explainOther'] } : {}),
    };

    setErrors(missing);

    if (Object.keys(missing).length > 0) {
      return;
    }

    setBusy(true);

    try {
      const outcome = await sendReaderAction(
        code,
        'flags',
        { reason, details: details.trim() || null, turnstile_token: token },
        copy['issue.action.failed'],
      );

      if (outcome.kind === 'ok') {
        const hours = (outcome.body as { data?: { review_hours?: unknown } } | null)?.data?.review_hours;

        setReviewHours(typeof hours === 'number' ? hours : 24);

        return;
      }

      if (outcome.kind === 'invalid') {
        setErrors(
          fieldSentences(
            outcome.rules,
            outcome.errors,
            { reason: copy['issue.flag.reason'], details: copy['issue.flag.details'] },
            copy,
            locale,
          ),
        );
        setError(copy['issue.action.failed']);
      } else {
        setError(refusalSentence(outcome.refusal, copy, locale));
      }
    } catch {
      setError(copy['issue.action.offline']);
    } finally {
      setBusy(false);
      setToken(null);
      setAttempt((current) => current + 1);
    }
  }

  if (reviewHours !== null) {
    return (
      <Alert role="status">
        <AlertDescription>
          {copy['issue.flag.sent'].replaceAll('{hours}', formatNumber(reviewHours, locale))}
        </AlertDescription>
      </Alert>
    );
  }

  return (
    <form
      noValidate
      className="space-y-4 rounded-control border border-border bg-card p-4"
      onSubmit={(event) => void send(event)}
    >
      <p className="text-sm text-muted-foreground">{copy['issue.flag.intro']}</p>

      <FieldSet>
        <FieldLegend id="flag-reason-legend">{copy['issue.flag.reason']}</FieldLegend>
        <RadioGroup
          className="gap-0"
          aria-labelledby="flag-reason-legend"
          aria-describedby="flag-reason-error"
          value={reason ?? ''}
          onValueChange={(value) => setReason(value as FlagReason)}
        >
          {FLAG_REASONS.map((option) => (
            <Label key={option} className="flex min-h-11 items-center gap-3 font-normal">
              <RadioGroupItem value={option} />
              {copy[`issue.flag.reason.${option}`]}
            </Label>
          ))}
        </RadioGroup>
        <FieldError id="flag-reason-error">{errors.reason}</FieldError>
      </FieldSet>

      <FormField
        label={detailsRequired ? copy['issue.flag.detailsRequired'] : copy['issue.flag.details']}
        htmlFor="flag-details"
        help={copy['issue.flag.detailsHelp']}
        error={errors.details}
      >
        <Textarea
          id="flag-details"
          rows={3}
          maxLength={MAX_FLAG_DETAILS}
          required={detailsRequired}
          aria-invalid={errors.details === undefined ? undefined : true}
          aria-describedby={errors.details === undefined ? undefined : 'flag-details-error'}
          value={details}
          onChange={(event) => setDetails(event.target.value)}
        />
      </FormField>

      {turnstileSiteKey === null ? null : (
        <Turnstile key={attempt} siteKey={turnstileSiteKey} locale={locale} onToken={setToken} />
      )}

      {error === null ? null : (
        <p role="alert" className="text-sm font-medium text-destructive">
          {error}
        </p>
      )}

      <Button type="submit" disabled={busy || (turnstileSiteKey !== null && token === null)}>
        {busy ? copy['issue.action.sending'] : copy['issue.flag.send']}
      </Button>
    </form>
  );
}
