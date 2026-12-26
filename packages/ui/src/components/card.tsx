import * as React from 'react';
import { Slot } from '@radix-ui/react-slot';

import { cn } from '@workspace/ui/lib/utils';

/**
 * A card, optionally rendered as something else.
 *
 * `asChild` is what lets a whole card be one link — a search hit, a picker row,
 * a ward tile — rather than a div containing a small anchor. The difference is
 * the size of the tap target: on a phone, a card with a link inside it means
 * aiming at a line of text, and a card that IS the link means hitting anywhere
 * in it (--tap-target, NFR-ACC-03).
 *
 * Same pattern as Button and Badge, which have had it since the registry
 * components arrived. This is the one that was described in the docs without
 * being implemented, so a card meant to be a link was silently a card with a
 * link in it.
 *
 * `block` because the element it becomes may be inline. An <a> is: with block
 * content inside it, its border and background wrapped each line box
 * separately, which drew the municipality list as stray vertical rules with no
 * card around the text. A <div> is block already, so this changes nothing for
 * plain cards.
 */
function Card({
  className,
  asChild = false,
  ...props
}: React.ComponentProps<'div'> & { asChild?: boolean }) {
  const Comp = asChild ? Slot : 'div';

  return (
    <Comp
      data-slot="card"
      className={cn('block rounded-card border border-border bg-card text-card-foreground', className)}
      {...props}
    />
  );
}

function CardHeader({ className, ...props }: React.ComponentProps<'div'>) {
  return <div data-slot="card-header" className={cn('flex flex-col gap-1 p-4', className)} {...props} />;
}

/**
 * A card's title, optionally rendered as something else.
 *
 * `asChild` exists because a card that IS the page — an account form, the
 * staff sign-in — needs its title to be the page's <h1>, and a card inside a
 * list of cards must not be. A div for both leaves a page with no level-one
 * heading, which is what axe found on every account screen: the heading was
 * there, styled and visible, and announced as ordinary text.
 */
function CardTitle({
  className,
  asChild = false,
  ...props
}: React.ComponentProps<'div'> & { asChild?: boolean }) {
  const Component = asChild ? Slot : 'div';

  return (
    <Component
      data-slot="card-title"
      className={cn('font-display text-[17px] font-semibold leading-snug', className)}
      {...props}
    />
  );
}

function CardDescription({ className, ...props }: React.ComponentProps<'div'>) {
  return (
    <div data-slot="card-description" className={cn('text-sm text-muted-foreground', className)} {...props} />
  );
}

/**
 * A card's body.
 *
 * The padding drops its top edge only when something precedes it — a header,
 * a plate — because that something has already paid for the gap. The registry
 * ships this as a flat `pt-0`, which assumes every card has a header; most of
 * ours do not, and each of those call sites had patched the missing top
 * padding back in its own way (`pt-6` here, `py-4` there, `p-4` elsewhere).
 * Those three answers to one question were the uneven spacing. Now the card
 * answers it, and no call site has to.
 */
function CardContent({ className, ...props }: React.ComponentProps<'div'>) {
  return (
    <div
      data-slot="card-content"
      className={cn('p-4 [&:not(:first-child)]:pt-0', className)}
      {...props}
    />
  );
}

function CardFooter({ className, ...props }: React.ComponentProps<'div'>) {
  return <div data-slot="card-footer" className={cn('flex items-center p-4 [&:not(:first-child)]:pt-0', className)} {...props} />;
}

export { Card, CardHeader, CardTitle, CardDescription, CardContent, CardFooter };
