import * as React from 'react';
import { ChevronDownIcon } from 'lucide-react';

import { cn } from '@workspace/ui/lib/utils';

/**
 * The registry's native select, and deliberately not its Radix `Select`: this
 * one works before any JavaScript settles, and it opens the picker the
 * reader's phone already taught them.
 *
 * Sized like the other controls here rather than the registry's h-9: the
 * default matches Input, and "sm" still clears 44px, as Button's does. The
 * default fills its container and "sm" hugs its content, for a filter bar.
 */
function NativeSelect({
  className,
  size = 'default',
  ...props
}: Omit<React.ComponentProps<'select'>, 'size'> & { size?: 'sm' | 'default' }) {
  return (
    <div
      data-slot="native-select-wrapper"
      data-size={size}
      className="relative w-full has-[select:disabled]:opacity-50 data-[size=sm]:w-fit"
    >
      <select
        data-slot="native-select"
        data-size={size}
        className={cn(
          'h-12 w-full min-w-0 appearance-none rounded-control border border-input bg-card py-2 ps-3 pe-9 text-base text-foreground',
          'disabled:cursor-not-allowed data-[size=sm]:h-11 data-[size=sm]:text-sm',
          className,
        )}
        {...props}
      />
      <ChevronDownIcon
        aria-hidden="true"
        data-slot="native-select-icon"
        className="pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
      />
    </div>
  );
}

function NativeSelectOption({ className, ...props }: React.ComponentProps<'option'>) {
  return (
    <option
      data-slot="native-select-option"
      className={cn('bg-[Canvas] text-[CanvasText]', className)}
      {...props}
    />
  );
}

export { NativeSelect, NativeSelectOption };
