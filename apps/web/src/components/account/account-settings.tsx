'use client';

import { Download, TriangleAlert } from 'lucide-react';
import Link from 'next/link';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { Card, CardContent } from '@workspace/ui/components/card';
import { AccountPanel, FormError, PasswordField } from '@/components/account/account-panel';
import type { Copy } from '@/components/account/account-panel';
import type { Locale } from '@/i18n/config';
import { fetchMe, interpret, waitMessage } from '@/lib/account-auth';
import { deleteAccount, downloadExport, readDeletionState, refusalReason } from '@/lib/account-settings';
import { longDate } from '@/lib/issues';
import type { DeletionState } from '@/lib/account-settings';

/**
 * Account settings (HW-E30-F03-T03; docs/12 §15).
 *
 * Two things live here and nothing else: a copy of everything the account
 * holds, and the end of the account. They are on one screen and in that order
 * on purpose — a person who has decided to leave should pass the export on
 * their way to the thing they came for, rather than find out afterwards that
 * it existed.
 *
 * The screen never pretends the deletion is instant. The API answers 202 and
 * names the date it completes, and this says that date, because "your account
 * will be deleted" followed by being able to sign in for a week reads as a
 * platform that ignored the request.
 */
export function AccountSettings({ copy, locale }: { copy: Copy; locale: Locale }) {
  const [signedOut, setSignedOut] = useState(false);
  const [checking, setChecking] = useState(true);

  const [exporting, setExporting] = useState(false);
  const [exportError, setExportError] = useState<string | null>(null);

  const [confirming, setConfirming] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState<string | null>(null);
  const [done, setDone] = useState<DeletionState | null>(null);

  // Who is signed in. A visitor who followed a link here is told to sign in
  // rather than shown a password box that cannot work.
  useEffect(() => {
    let live = true;

    void fetchMe().then((me) => {
      if (live) {
        setSignedOut(me === null);
        setChecking(false);
      }
    });

    return () => {
      live = false;
    };
  }, []);

  async function onExport() {
    setExporting(true);
    setExportError(null);

    try {
      const status = await downloadExport();

      if (status === 401) {
        setSignedOut(true);
      } else if (status !== 200) {
        setExportError(copy['settings.exportFailed']);
      }
    } catch {
      setExportError(copy['settings.exportFailed']);
    } finally {
      setExporting(false);
    }
  }

  async function onDelete(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    const form = event.currentTarget;
    const password = String(new FormData(form).get('password') ?? '');

    setDeleting(true);
    setDeleteError(null);

    const response = await deleteAccount(password);
    const outcome = interpret(
      response.status,
      response.body,
      response.retryAfter,
      copy['settings.deleteFailed'],
    );

    setDeleting(false);

    if (outcome.kind === 'ok') {
      form.reset();
      setConfirming(false);
      setDone(readDeletionState(response.body));

      return;
    }

    if (outcome.kind === 'throttled') {
      setDeleteError(waitMessage(outcome.retryAfterSeconds, copy['settings.deleteThrottled']));

      return;
    }

    if (response.status === 401) {
      setSignedOut(true);

      return;
    }

    /*
     * The API's own `detail` is never shown. It is written in English on
     * every endpoint of this API, and this is a Nepali form; the endpoint
     * sends a `reason` so that the words can come from the catalogue.
     */
    const reason = refusalReason(response.body);

    setDeleteError(
      reason === 'password_incorrect'
        ? copy['settings.wrongPassword']
        : copy['settings.deleteFailed'],
    );
  }

  if (checking) {
    return (
      <AccountPanel title={copy['settings.title']}>
        <p className="text-muted-foreground">{copy['settings.loading']}</p>
      </AccountPanel>
    );
  }

  if (signedOut) {
    return (
      <AccountPanel title={copy['settings.title']} description={copy['settings.signedOut']}>
        <Button asChild className="w-full">
          <Link href={`/${locale}/account/sign-in`}>{copy['signIn.submit']}</Link>
        </Button>
      </AccountPanel>
    );
  }

  /*
   * Once it is under way there is nothing left to do on this screen, so it
   * stops being a screen with buttons. Leaving the password box there would
   * invite a second ask that the API answers with the same yes, which reads
   * as nothing having happened the first time.
   */
  if (done !== null) {
    return (
      <AccountPanel title={copy['settings.title']}>
        <Alert variant="paused">
          <AlertTitle>{copy['settings.underway']}</AlertTitle>
          <AlertDescription>
            <p>{copy['settings.underwayBody']}</p>
            {done.completes_after === null ? null : (
              <p className="mt-2 font-medium">
                {copy['settings.completesOn'].replaceAll('{date}', longDate(done.completes_after, locale))}
              </p>
            )}
          </AlertDescription>
        </Alert>
      </AccountPanel>
    );
  }

  return (
    <div className="mx-auto w-full max-w-md space-y-4">
      <AccountPanel title={copy['settings.title']} description={copy['settings.intro']}>
        <div className="space-y-2">
          <h2 className="font-display text-[17px] font-semibold">{copy['settings.exportTitle']}</h2>
          <p className="text-muted-foreground">{copy['settings.exportBody']}</p>
          <FormError message={exportError} />
          <Button type="button" variant="outline" className="w-full" onClick={() => void onExport()} disabled={exporting}>
            <Download aria-hidden="true" className="size-5" />
            {exporting ? copy['settings.exporting'] : copy['settings.exportAction']}
          </Button>
        </div>
      </AccountPanel>

      {/*
        A separate card, not a section of the first. The two actions on this
        screen are not of the same weight, and a destructive button sharing a
        card with a harmless one is how somebody presses the wrong one.
      */}
      <Card className="mx-auto w-full max-w-md border-destructive/40">
        <CardContent className="space-y-3">
          <h2 className="flex items-center gap-2 font-display text-[17px] font-semibold">
            <TriangleAlert aria-hidden="true" className="size-5 text-destructive" />
            {copy['settings.deleteTitle']}
          </h2>

          <p className="text-muted-foreground">{copy['settings.deleteBody']}</p>

          {/*
            What actually happens, in the order it happens, because §15's
            answer is not the one a reader assumes: a published report does
            not disappear, it stops being theirs.
          */}
          <ul className="list-disc space-y-1 ps-5 text-muted-foreground">
            <li>{copy['settings.deletePoint1']}</li>
            <li>{copy['settings.deletePoint2']}</li>
            <li>{copy['settings.deletePoint3']}</li>
          </ul>

          {confirming ? (
            <form onSubmit={(event) => void onDelete(event)} className="space-y-3" noValidate>
              <FormError message={deleteError} />

              <PasswordField
                label={copy['settings.deletePassword']}
                name="password"
                copy={copy}
                help={copy['settings.deletePasswordHelp']}
              />

              <div className="flex gap-2">
                <Button type="submit" variant="destructive" className="flex-1" disabled={deleting}>
                  {deleting ? copy['settings.deleting'] : copy['settings.deleteConfirm']}
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => {
                    setConfirming(false);
                    setDeleteError(null);
                  }}
                >
                  {copy['settings.cancel']}
                </Button>
              </div>
            </form>
          ) : (
            <Button type="button" variant="destructive" className="w-full" onClick={() => setConfirming(true)}>
              {copy['settings.deleteAction']}
            </Button>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
