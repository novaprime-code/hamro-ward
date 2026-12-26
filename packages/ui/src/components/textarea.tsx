import * as React from 'react';

import { cn } from '@workspace/ui/lib/utils';

/** The registry's, with Input's surface, type size and disabled state, and no ring classes. */
function Textarea({ className, ...props }: React.ComponentProps<'textarea'>) {
  return (
    <textarea
      data-slot="textarea"
      className={cn(
        'flex min-h-32 w-full rounded-control border border-input bg-card px-3 py-2 text-base text-foreground',
        'placeholder:text-muted-foreground',
        'disabled:cursor-not-allowed disabled:opacity-50',
        className,
      )}
      {...props}
    />
  );
}

export { Textarea };
