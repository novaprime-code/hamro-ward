'use client';

import dynamic from 'next/dynamic';
import Link from 'next/link';
import { useEffect, useState } from 'react';

import { buttonVariants } from '@workspace/ui/components/button';
import type { AccountLabels } from '@/components/layout/account-menu';
import type { Locale } from '@/i18n/config';
import { fetchMe, fortifyRequest, type Me } from '@/lib/account-auth';

/** Fixed size, so the header keeps its shape until the answer lands. */
function Placeholder() {
  return <div className="h-11 w-20" aria-hidden="true" />;
}

/*
 * Fetched only once somebody turns out to be signed in. The menu brings Radix
 * and its positioning engine, and this header is on every public page: a
 * signed-out reader on mobile data should not pay for a menu they cannot open.
 */
const AccountMenu = dynamic(
  () => import('@/components/layout/account-menu').then((module) => module.AccountMenu),
  { ssr: false, loading: Placeholder },
);

/**
 * The account corner of the header (HW-E30-F01-T04; docs/12 §11.4, 09 §5.6).
 *
 * Every public page is cached and served identically to everyone, which is
 * what keeps the site fast on a slow connection — and it means the header
 * cannot know who is reading while it renders. So this renders a placeholder
 * on the server and asks `/api/v1/me` once the page is interactive. The
 * placeholder is the same width as what replaces it, so the header does not
 * jump when the answer arrives.
 *
 * A menu rather than a row of links: signed in, there are three destinations
 * and a header on a phone has room for none of them.
 */
export function AccountArea({
  locale,
  labels,
}: {
  locale: Locale;
  labels: AccountLabels;
}) {
  // undefined is "we have not asked yet" — distinct from null, "nobody is
  // signed in". Only the second should show a Sign in link.
  const [me, setMe] = useState<Me | null | undefined>(undefined);

  useEffect(() => {
    void (async () => {
      try {
        setMe(await fetchMe());
      } catch {
        // An unreachable API is not a signed-out visitor, but there is
        // nothing useful to show either; the rest of the page still works.
        setMe(null);
      }
    })();
  }, []);

  async function signOut() {
    await fortifyRequest('POST', '/logout');
    setMe(null);
    /*
     * A full reload, not a router refresh: signing out changes nothing that
     * is rendered on the server, and the pages this visitor has cached in
     * the client router were never user-specific to begin with.
     *
     * The rule below wants router.push, which keeps that client cache — the
     * one thing a sign-out should not keep. Discarding it is the point.
     */
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination -- see above
    window.location.assign(`/${locale}`);
  }

  if (me === undefined) {
    return <Placeholder />;
  }

  if (me === null) {
    return (
      <Link
        href={`/${locale}/account/sign-in`}
        className={buttonVariants({ variant: 'ghost', size: 'sm' })}
      >
        {labels.signIn}
      </Link>
    );
  }

  return <AccountMenu locale={locale} me={me} labels={labels} onSignOut={() => void signOut()} />;
}
