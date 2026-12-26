'use client';

import * as React from 'react';
import * as TogglePrimitive from '@radix-ui/react-toggle';
import { cva } from 'class-variance-authority';
import type { VariantProps } from 'class-variance-authority';

import { cn } from '@workspace/ui/lib/utils';

/**
 * A button that stays pressed (`aria-pressed`).
 *
 * Sizes clear 44px, as Button's do. The pressed state carries the brand
 * border as well as the wash: the wash alone is a faint tint in the lighter
 * palettes, and a choice has to be visible at a glance.
 */
const toggleVariants = cva(
  'inline-flex items-center justify-center gap-2 rounded-control border text-base transition-colors hover:bg-muted disabled:pointer-events-none disabled:opacity-50 data-[state=on]:border-primary data-[state=on]:bg-accent data-[state=on]:font-medium data-[state=on]:text-accent-foreground [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*=size-])]:size-4',
  {
    variants: {
      variant: {
        default: 'border-transparent bg-transparent',
        outline: 'border-border bg-card',
      },
      size: {
        default: 'h-11 min-w-11 px-4',
        sm: 'h-11 min-w-11 px-3 text-sm',
      },
    },
    defaultVariants: { variant: 'default', size: 'default' },
  },
);

function Toggle({
  className,
  variant,
  size,
  ...props
}: React.ComponentProps<typeof TogglePrimitive.Root> & VariantProps<typeof toggleVariants>) {
  return (
    <TogglePrimitive.Root
      data-slot="toggle"
      className={cn(toggleVariants({ variant, size }), className)}
      {...props}
    />
  );
}

export { Toggle, toggleVariants };
