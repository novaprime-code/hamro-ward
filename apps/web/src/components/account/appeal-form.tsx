'use client';

import { useState } from 'react';
import type { FormEvent } from 'react';

import { Button } from '@workspace/ui/components/button';
import { Textarea } from '@workspace/ui/components/textarea';
import { FormError } from '@/components/account/account-panel';
import type { Copy } from '@/components/account/account-panel';
import { FormField } from '@/components/form/form-field';
import type { Locale } from '@/i18n/config';
import { interpret, waitMessage } from '@/lib/account-auth';
import { appealReport, MAX_APPEAL, type MyReportDetail } from '@/lib/my-reports';
import { refusalSentence } from '@/lib/refusals';
import { fieldSentences } from '@/lib/validation';

/**
 * "This refusal was a mistake" (HW-E15-F02-T03, FR-ISS-15).
 *
 * It says before the box, not after sending, that this can be done once:
 * somebody who finds out afterwards has spent their only one on "why??".
 */
export function AppealForm({
  code,
  copy,
  locale,
  onAppealed,
}: {
  code: string;
  copy: Copy;
  locale: Locale;
  onAppealed: (report: MyReportDetail) => void;
}) {
  const [message, setMessage] = useState('');
  const [problem, setProblem] = useState<string | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);

    if (message.trim() === '') {
      setProblem(copy['reports.appeal.empty']);

      return;
    }

    setProblem(undefined);
    setBusy(true);

    try {
      const response = await appealReport(code, message.trim());
      const outcome = interpret(response.status, response.body, response.retryAfter, copy.offline);

      if (outcome.kind === 'ok') {
        const report = (outcome.body as { data?: MyReportDetail } | null)?.data;

        if (report !== undefined) {
          onAppealed(report);
        }
      } else if (outcome.kind === 'invalid') {
        setProblem(
          fieldSentences(outcome.rules, outcome.errors, { message: copy['reports.appeal.label'] }, copy, locale).message,
        );
      } else if (outcome.kind === 'throttled') {
        setError(waitMessage(outcome.retryAfterSeconds, copy.wait));
      } else {
        setError(refusalSentence(outcome.refusal, copy, locale));
      }
    } catch {
      setError(copy.offline);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form noValidate className="space-y-4" onSubmit={(event) => void send(event)}>
      <div className="space-y-1">
        <h3 className="font-display text-lg">{copy['reports.appeal.title']}</h3>
        <p className="text-sm text-muted-foreground">{copy['reports.appeal.intro']}</p>
      </div>

      <FormError message={error} />

      <FormField label={copy['reports.appeal.label']} htmlFor="appeal" error={problem}>
        <Textarea
          id="appeal"
          rows={4}
          required
          maxLength={MAX_APPEAL}
          aria-invalid={problem === undefined ? undefined : true}
          aria-describedby={problem === undefined ? undefined : 'appeal-error'}
          value={message}
          onChange={(event) => setMessage(event.target.value)}
        />
      </FormField>

      <Button type="submit" disabled={busy}>
        {busy ? copy['reports.appeal.sending'] : copy['reports.appeal.send']}
      </Button>
    </form>
  );
}
