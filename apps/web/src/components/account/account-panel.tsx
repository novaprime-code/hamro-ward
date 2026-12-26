'use client';

import { Eye, EyeOff } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';

import { Alert, AlertDescription } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@workspace/ui/components/card';
import { InputGroup, InputGroupAddon, InputGroupInput } from '@workspace/ui/components/input-group';
import { FormField } from '@/components/form/form-field';

/**
 * The frame every account screen shares (HW-E30-F01-T03; docs/09 §5.6).
 *
 * One card, narrow, centred: these are the only pages on the public site that
 * ask for something rather than tell the reader something, and looking
 * different from the ward pages is the point — it is how someone can see at a
 * glance that they are on a form that will take their password.
 */

/**
 * The account strings for one locale, with the `account.` prefix dropped.
 * Built on the server (the catalogues are server-only) and handed down, so
 * these components never import a catalogue of their own.
 */
export type Copy = Record<string, string>;

export function AccountPanel({
  title,
  description,
  children,
}: {
  title: string;
  description?: string;
  children: ReactNode;
}) {
  return (
    <Card className="mx-auto w-full max-w-md">
      <CardHeader>
        {/* The page's own heading: every account screen is this one card, so
            its title is the h1 and nothing else on the page competes. */}
        <CardTitle asChild className="font-display text-[22px]">
          <h1>{title}</h1>
        </CardTitle>
        {description === undefined || description === '' ? null : (
          <CardDescription>{description}</CardDescription>
        )}
      </CardHeader>
      <CardContent>{children}</CardContent>
    </Card>
  );
}

/**
 * A password box with a show/hide toggle (09 §5.6).
 *
 * The toggle matters more here than it looks: the minimum is ten characters,
 * the advice is to use a sentence, and a long passphrase typed blind on a
 * phone keyboard is a long passphrase typed wrong.
 */
export function PasswordField({
  label,
  name,
  copy,
  help,
  error,
  autoComplete = 'current-password',
}: {
  label: string;
  name: string;
  copy: Copy;
  help?: string;
  error?: string;
  autoComplete?: string;
}) {
  const id = useId();
  const [shown, setShown] = useState(false);

  return (
    <FormField label={label} htmlFor={id} help={help} error={error}>
      <InputGroup>
        <InputGroupInput
          id={id}
          name={name}
          type={shown ? 'text' : 'password'}
          autoComplete={autoComplete}
          aria-describedby={error === undefined ? undefined : `${id}-error`}
          aria-invalid={error === undefined ? undefined : true}
          required
        />
        <InputGroupAddon>
          <Button
            type="button"
            variant="ghost"
            size="icon"
            onClick={() => setShown((was) => !was)}
            // Labelled, not titled: a title is invisible to a touch screen, and
            // the icon alone says nothing to a screen reader.
            aria-label={shown ? copy.hidePassword : copy.showPassword}
            aria-pressed={shown}
          >
            {shown ? <EyeOff aria-hidden="true" /> : <Eye aria-hidden="true" />}
          </Button>
        </InputGroupAddon>
      </InputGroup>
    </FormField>
  );
}

/** Whatever went wrong, said once, at the top, and announced. */
export function FormError({ message }: { message: string | null }) {
  if (message === null) {
    return null;
  }

  return (
    <Alert variant="destructive" role="alert" className="mb-4">
      <AlertDescription>{message}</AlertDescription>
    </Alert>
  );
}
