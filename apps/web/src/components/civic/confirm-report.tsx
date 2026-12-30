'use client';

import { Check, Users } from 'lucide-react';
import dynamic from 'next/dynamic';
import { useState } from 'react';

import { Button } from '@workspace/ui/components/button';
import { formatNumber, type Locale } from '@/i18n/config';
import { confirmationsKey, confirmedCount, sendReaderAction } from '@/lib/reader-actions';
import { refusalSentence } from '@/lib/refusals';

const Turnstile = dynamic(() => import('@/components/form/turnstile').then((module) => module.Turnstile));

/**
 * "I see this too" (HW-E11-F04, FR-ISS-14).
 *
 * One tap, no account. The thanks says that a connection counts once, because
 * the number may not move — somebody in the house has already tapped, or this
 * is where the report came from — and a button that seems to do nothing gets
 * tapped again.
 */
export function ConfirmReport({
  code,
  count,
  locale,
  copy,
  turnstileSiteKey,
}: {
  code: string;
  count: number;
  locale: Locale;
  copy: Record<string, string>;
  turnstileSiteKey: string | null;
}) {
  const [shown, setShown] = useState(count);
  const [stage, setStage] = useState<'idle' | 'checking' | 'sending' | 'done'>('idle');
  const [error, setError] = useState<string | null>(null);

  async function send(token: string | null) {
    setStage('sending');
    setError(null);

    try {
      const outcome = await sendReaderAction(
        code,
        'confirmations',
        { turnstile_token: token },
        copy['issue.action.failed'],
      );

      if (outcome.kind === 'ok') {
        setShown((current) => confirmedCount(outcome.body) ?? current);
        setStage('done');

        return;
      }

      setError(
        outcome.kind === 'invalid' ? copy['issue.action.failed'] : refusalSentence(outcome.refusal, copy, locale),
      );
    } catch {
      setError(copy['issue.action.offline']);
    }

    setStage('idle');
  }

  return (
    <section className="space-y-3 rounded-control border border-border bg-card p-4" aria-labelledby="confirm-heading">
      <h2 id="confirm-heading" className="flex items-center gap-2 font-medium">
        <Users aria-hidden="true" className="size-4 shrink-0" />
        {copy[confirmationsKey(shown)].replaceAll('{count}', formatNumber(shown, locale))}
      </h2>

      {stage === 'done' ? null : (
        <Button
          type="button"
          variant="outline"
          disabled={stage !== 'idle'}
          onClick={() => {
            if (turnstileSiteKey === null) {
              void send(null);
            } else {
              setError(null);
              setStage('checking');
            }
          }}
        >
          {stage === 'idle' ? copy['issue.confirm.button'] : copy['issue.action.sending']}
        </Button>
      )}

      {stage === 'checking' && turnstileSiteKey !== null ? (
        <Turnstile
          siteKey={turnstileSiteKey}
          locale={locale}
          onToken={(token) => {
            if (token !== null) {
              void send(token);
            }
          }}
        />
      ) : null}

      <p role="status" className="text-sm text-muted-foreground empty:hidden">
        {stage === 'done' ? (
          <>
            <Check aria-hidden="true" className="mr-1 inline size-4" />
            {copy['issue.confirm.done']}
          </>
        ) : null}
      </p>
      {error === null ? null : (
        <p role="alert" className="text-sm font-medium text-destructive">
          {error}
        </p>
      )}
    </section>
  );
}
