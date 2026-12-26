import type { ReactNode } from 'react';

import { Field, FieldDescription, FieldError, FieldLabel } from '@workspace/ui/components/field';

/**
 * A label, its control, its help and the API's complaint about it: shadcn's
 * Field parts in the one arrangement every form on the site uses.
 */
export function FormField({
  label,
  htmlFor,
  help,
  error,
  children,
}: {
  label: string;
  htmlFor: string;
  help?: string;
  error?: string;
  children: ReactNode;
}) {
  return (
    <Field>
      <FieldLabel htmlFor={htmlFor}>{label}</FieldLabel>
      {children}
      {help === undefined ? null : <FieldDescription>{help}</FieldDescription>}
      <FieldError id={`${htmlFor}-error`}>{error}</FieldError>
    </Field>
  );
}
