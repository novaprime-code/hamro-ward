'use client';

import Link from 'next/link';
import { useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { Card, CardContent } from '@workspace/ui/components/card';
import { formatNumber } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import { fill, type Receipt as ReceiptData } from '@/lib/report';

/**
 * The receipt (HW-E11-F02-T02; 09 §5.5).
 *
 * A step of the flow rather than a page of its own, deliberately: a tracking
 * code in a URL would be in the browser's history, in the back button, and in
 * any referrer the next click sends. It is the one thing that opens a report,
 * so it stays in memory and on the screen.
 *
 * The promise is the server's: `review_hours` comes back with the receipt
 * rather than being written into this copy, so the sentence cannot promise
 * twenty-four hours after the operator has changed it.
 */
export function Receipt({
  receipt,
  copy,
  locale,
  onAnother,
}: {
  receipt: ReceiptData;
  copy: Record<string, string>;
  locale: Locale;
  onAnother: () => void;
}) {
  const [copied, setCopied] = useState(false);

  return (
    <Card className="mx-auto w-full max-w-md">
      <CardContent className="space-y-4">
        <Alert>
          <AlertTitle>{copy['receipt.title']}</AlertTitle>
          <AlertDescription>
            {fill(copy['receipt.body'], { hours: formatNumber(receipt.review_hours, locale) })}
          </AlertDescription>
        </Alert>

        <div className="space-y-1.5">
          <p className="text-sm font-medium">{copy['receipt.code']}</p>
          {/*
            Latin characters and left-to-right, in both languages: the code is
            read out over the phone and typed back in, and Devanagari numerals
            here would be a different string from the one the API answers to.
          */}
          <p className="rounded-control border border-border bg-muted p-3 text-center font-mono text-lg" dir="ltr">
            {receipt.public_id}
          </p>
          <p className="text-sm text-muted-foreground">{copy['receipt.codeHelp']}</p>
        </div>

        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            variant="outline"
            onClick={() => {
              void navigator.clipboard?.writeText(receipt.public_id).then(() => setCopied(true));
            }}
          >
            {copied ? copy['receipt.copied'] : copy['receipt.copy']}
          </Button>
          {/*
           * "See My reports" (09 §5.5), which HW-E30-F03 finally made real.
           * It was deliberately absent until then: the screen it opens did
           * not exist, and a button to a 404 would be worse than no button.
           */}
          <Button asChild variant="outline">
            <Link href={`/${locale}/account/reports`}>{copy['receipt.myReports']}</Link>
          </Button>
          <Button type="button" onClick={onAnother}>
            {copy['receipt.another']}
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}
