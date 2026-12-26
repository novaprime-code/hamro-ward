'use client';

import * as React from 'react';
import * as LabelPrimitive from '@radix-ui/react-label';

import { cn } from '@workspace/ui/lib/utils';

/**
 * leading-snug where the registry has leading-none: a Devanagari label that
 * wraps at line-height 1 runs its matras into the line above (NFR-ACC-02).
 */
function Label({ className, ...props }: React.ComponentProps<typeof LabelPrimitive.Root>) {
  return (
    <LabelPrimitive.Root
      data-slot="label"
      className={cn(
        'flex items-center gap-2 text-sm font-medium leading-snug select-none',
        className,
      )}
      {...props}
    />
  );
}

export { Label };
