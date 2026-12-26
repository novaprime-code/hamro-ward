import * as React from 'react';

import { Input } from '@workspace/ui/components/input';
import { cn } from '@workspace/ui/lib/utils';

/**
 * An input with something inside its border: a search icon, a show-password
 * button. The group draws the border and the focus outline, so both go round
 * the whole control rather than round the text box in the middle of it.
 *
 * `outline-none!` on the input because the site's focus rule is unlayered and
 * would otherwise win; the group's outline replaces it, it is not removed.
 */
function InputGroup({ className, ...props }: React.ComponentProps<'div'>) {
  return (
    <div
      data-slot="input-group"
      className={cn(
        'relative flex h-12 w-full min-w-0 items-center rounded-control border border-input bg-card',
        'has-[[data-slot=input-group-control]:focus-visible]:outline-3 has-[[data-slot=input-group-control]:focus-visible]:outline-offset-2 has-[[data-slot=input-group-control]:focus-visible]:outline-ring',
        className,
      )}
      {...props}
    />
  );
}

/** Sits before or after the input, by its place in the markup. */
function InputGroupAddon({ className, ...props }: React.ComponentProps<'span'>) {
  return (
    <span
      data-slot="input-group-addon"
      className={cn(
        'flex shrink-0 items-center text-muted-foreground first:ps-3 [&>svg]:pointer-events-none [&>svg]:size-5',
        className,
      )}
      {...props}
    />
  );
}

function InputGroupInput({ className, ...props }: React.ComponentProps<typeof Input>) {
  return (
    <Input
      data-slot="input-group-control"
      className={cn('h-full min-w-0 flex-1 border-0 bg-transparent focus-visible:outline-none!', className)}
      {...props}
    />
  );
}

export { InputGroup, InputGroupAddon, InputGroupInput };
