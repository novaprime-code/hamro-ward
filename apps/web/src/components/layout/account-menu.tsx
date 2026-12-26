'use client';

import { UserRound } from 'lucide-react';
import Link from 'next/link';

import { Button } from '@workspace/ui/components/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@workspace/ui/components/dropdown-menu';
import type { Locale } from '@/i18n/config';
import type { Me } from '@/lib/account-auth';

export type AccountLabels = {
  signIn: string;
  account: string;
  myWards: string;
  myReports: string;
  settings: string;
  signOut: string;
  verifyPending: string;
};

/**
 * The signed-in half of the header's account corner.
 *
 * Import it through next/dynamic, as AccountArea does — see the note there.
 * Focus, arrow keys, Escape and the outside tap are all Radix's.
 */
export function AccountMenu({
  locale,
  me,
  labels,
  onSignOut,
}: {
  locale: Locale;
  me: Me;
  labels: AccountLabels;
  onSignOut: () => void;
}) {
  return (
    // Not modal: it is a corner of the header, not a reason to lock the page.
    <DropdownMenu modal={false}>
      <DropdownMenuTrigger asChild>
        <Button type="button" variant="ghost" size="sm">
          {/* The name is worth the width only when there is width to spare. On
              a phone the header already carries a logo, search and the language
              switch, and a fourth label pushes the site name onto two lines. */}
          <UserRound aria-hidden="true" className="sm:hidden" />
          <span className="hidden max-w-24 truncate sm:inline">{me.display_name}</span>
          <span className="sr-only sm:hidden">{labels.account}</span>
          {me.email_verified ? null : (
            // A dot, not a word: the header is not where this is explained, and
            // the label carries the meaning for anyone not seeing colour.
            <span
              className="size-2 rounded-full bg-destructive"
              role="img"
              aria-label={labels.verifyPending}
            />
          )}
        </Button>
      </DropdownMenuTrigger>

      <DropdownMenuContent align="end" className="w-48">
        {/*
          Reports first, wards second. A saved ward is set up once and then
          forgotten; what brings somebody back to this menu is wanting to
          know what happened to something they reported.
        */}
        <DropdownMenuItem asChild>
          <Link href={`/${locale}/account/reports`}>{labels.myReports}</Link>
        </DropdownMenuItem>
        <DropdownMenuItem asChild>
          <Link href={`/${locale}/account/wards`}>{labels.myWards}</Link>
        </DropdownMenuItem>
        {/*
          Settings last of the three, because it is the one somebody comes
          to once: it holds the export and the end of the account, not
          anything they check on.
        */}
        <DropdownMenuItem asChild>
          <Link href={`/${locale}/account/settings`}>{labels.settings}</Link>
        </DropdownMenuItem>
        {me.email_verified ? null : (
          <DropdownMenuItem asChild>
            <Link href={`/${locale}/account/verify`}>{labels.verifyPending}</Link>
          </DropdownMenuItem>
        )}
        <DropdownMenuItem onSelect={onSignOut}>{labels.signOut}</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
