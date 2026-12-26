import * as React from 'react';

import { Label } from '@workspace/ui/components/label';
import { cn } from '@workspace/ui/lib/utils';

/**
 * The registry's field parts, vertical only: every form here is one column on
 * a phone, and none has needed the horizontal or container-query layouts.
 *
 * No role="group" on Field: with a single control inside, it only makes a
 * screen reader say "group" before each input.
 */
function Field({ className, ...props }: React.ComponentProps<'div'>) {
  return <div data-slot="field" className={cn('flex flex-col gap-1.5', className)} {...props} />;
}

function FieldLabel({ className, ...props }: React.ComponentProps<typeof Label>) {
  return <Label data-slot="field-label" className={cn('w-fit', className)} {...props} />;
}

function FieldDescription({ className, ...props }: React.ComponentProps<'p'>) {
  return (
    <p data-slot="field-description" className={cn('text-sm text-muted-foreground', className)} {...props} />
  );
}

/**
 * Not role="alert", unlike the registry's. Two reasons: the account forms
 * already announce a refusal once, at the top, and the report form's messages
 * change as somebody types, which would interrupt them at every key.
 */
function FieldError({ className, children, ...props }: React.ComponentProps<'p'>) {
  if (children === undefined || children === null || children === '') {
    return null;
  }

  return (
    <p data-slot="field-error" className={cn('text-sm font-medium text-destructive', className)} {...props}>
      {children}
    </p>
  );
}

function FieldSet({ className, ...props }: React.ComponentProps<'fieldset'>) {
  return <fieldset data-slot="field-set" className={cn('min-w-0', className)} {...props} />;
}

function FieldLegend({ className, ...props }: React.ComponentProps<'legend'>) {
  return (
    <legend data-slot="field-legend" className={cn('mb-2 text-sm font-medium', className)} {...props} />
  );
}

export { Field, FieldLabel, FieldDescription, FieldError, FieldSet, FieldLegend };
