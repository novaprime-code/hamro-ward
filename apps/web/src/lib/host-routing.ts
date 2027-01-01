/**
 * Which site a request is for (HW-E13-F02-T01, docs/12 §11.1, 06 TB4).
 *
 * One Next.js server answers two hosts. The public host serves the citizen
 * site; the admin host serves the staff dashboard and nothing else. Keeping
 * the decision in one pure function means the middleware stays a thin
 * wrapper and every branch can be tested without a server.
 *
 *  - Admin host: every page path is rewritten into the `/staff` tree, so a
 *    public page can never be reached there and a staff URL needs no prefix.
 *  - Public host: anything under `/staff` is a 404, whatever exists there.
 *  - Either host: Laravel's auth endpoints pass straight through to the
 *    rewrites in next.config.ts — they are not pages and have no locale.
 */

export type HostRoute =
  | { kind: 'staff'; pathname: string }
  | { kind: 'public' }
  | { kind: 'not-found' }
  | { kind: 'passthrough'; admin: boolean };

export const STAFF_PREFIX = '/staff';

/** Laravel (Fortify) endpoints, proxied by next.config.ts on both hosts. */
const AUTH_PATHS = ['/login', '/logout', '/register', '/forgot-password', '/reset-password', '/two-factor-challenge'];

function isAuthPath(pathname: string): boolean {
  return AUTH_PATHS.includes(pathname) || pathname.startsWith('/user/') || pathname.startsWith('/email/');
}

function isUnder(pathname: string, prefix: string): boolean {
  return pathname === prefix || pathname.startsWith(`${prefix}/`);
}

/**
 * Hosts are compared case-insensitively and with the port, as configured: a
 * staging admin host on :3000 is not the production one on :443.
 */
export function isAdminHost(host: string | null, adminHost: string | null): boolean {
  if (host === null || adminHost === null || adminHost === '') {
    return false;
  }

  return host.trim().toLowerCase() === adminHost.trim().toLowerCase();
}

export function routeFor(host: string | null, pathname: string, adminHost: string | null): HostRoute {
  const admin = isAdminHost(host, adminHost);

  if (isAuthPath(pathname)) {
    return { kind: 'passthrough', admin };
  }

  if (admin) {
    // Already inside the tree (a link rendered with the prefix) stays put;
    // everything else is mapped into it.
    return {
      kind: 'staff',
      pathname: isUnder(pathname, STAFF_PREFIX) ? pathname : `${STAFF_PREFIX}${pathname === '/' ? '' : pathname}`,
    };
  }

  return isUnder(pathname, STAFF_PREFIX) ? { kind: 'not-found' } : { kind: 'public' };
}

/**
 * Response headers for every admin-host response (06 TB4).
 *
 * Strict CSP with a per-request nonce: Next.js reads the policy from the
 * request headers and stamps the nonce on its own scripts, so no inline
 * script runs without it. Development keeps 'unsafe-eval' for React's
 * debugging tools and nothing else.
 */
export function staffSecurityHeaders(nonce: string, development = false): Record<string, string> {
  const scriptSrc = ["'self'", `'nonce-${nonce}'`, "'strict-dynamic'", ...(development ? ["'unsafe-eval'"] : [])];

  const policy = [
    "default-src 'self'",
    `script-src ${scriptSrc.join(' ')}`,
    // Tailwind and next/font emit style attributes and tags without nonces.
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob:",
    "font-src 'self'",
    "connect-src 'self'",
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
  ].join('; ');

  return {
    'Content-Security-Policy': policy,
    'X-Robots-Tag': 'noindex, nofollow',
    'Cache-Control': 'no-store',
  };
}

/**
 * Response headers for every public-host response (06 §19.3).
 *
 * The public site had no Content-Security-Policy at all until the v0.2
 * security review (HW-E01-F06-T01) went looking for the one §19.3 has
 * described since v0.1. `next.config.ts` was setting nosniff, a referrer
 * policy, X-Frame-Options and a permissions policy on every response, and
 * `staffSecurityHeaders` above was reached only on the admin host, so the
 * site every citizen actually uses was the one without a policy.
 *
 * **Why this is not the nonce policy §19.3 writes down** (`D-126`, measured
 * under `HW-E02-F07-T01`; `D-091` gave a different reason and that reason was
 * wrong). The mechanism is worse than a trade. Next.js stamps the nonce from
 * the policy on the REQUEST, which middleware sets per request — but it does
 * NOT take the page out of the cache for it. Serve a public nonce here and
 * the first reader gets a fresh render whose scripts carry nonce A; every
 * reader after that is served the SAME cached HTML, still carrying nonce A,
 * under a response header naming a new nonce B. The browser blocks every
 * script on the page.
 *
 * That was measured, not reasoned about: with a nonce on this policy, a
 * cached `/ne/sources` answered `x-nextjs-cache: HIT` with all 22 of its
 * script tags carrying the stale nonce, and Chromium refused ten scripts and
 * never hydrated the page. It fails in the cruellest order, too — correct on
 * the developer's first load, dead for everyone who comes after.
 *
 * So a nonce here is not "secure but slower"; implemented the way Next.js
 * offers it, it is a broken public site. It needs the nonce stamped AFTER the
 * cache, which means an edge worker this project does not have, or pages that
 * are never cached at all — and the cache is what makes the site usable on a
 * phone on a slow connection outside Kathmandu.
 *
 * What that buys is a defence against an injection path this site does not
 * have: React escapes everything, there is no `dangerouslySetInnerHTML`
 * anywhere in the tree, and no screen renders HTML a citizen supplied. The
 * first and the last are conventions; the middle one is now a test
 * (`host-routing.test.ts`), because the risk accepted here is only as bounded
 * as that sentence stays true.
 *
 * So script-src takes 'unsafe-inline' — Next.js streams its hydration data
 * in inline scripts, which without a nonce need it — and every other
 * directive is as tight as it goes. That is worth having on its own:
 * object-src and base-uri shut the two classic ways an injected tag escapes
 * a policy, form-action stops a planted form posting somewhere else,
 * connect-src stops a script talking to anywhere but this origin, and
 * frame-ancestors repeats X-Frame-Options for browsers that prefer it.
 *
 * Revisit when the public site is no longer cached at the edge, or when there
 * is a worker there to stamp the nonce after the cache. Not before: a nonce
 * added to this function without one of those two things breaks the site for
 * every reader but the first, which is why a test now guards it.
 *
 * @param mediaOrigin The published photographs' bucket, if the deployment
 *   has one (MEDIA_PUBLIC_ORIGIN). Photographs are plain `<img>` tags
 *   pointing at a host that is configuration, so a policy that did not know
 *   it would silently blank every photograph on the site. Unset — in
 *   development, and in any deployment that has not said — img-src falls
 *   back to https:, which is loose but never breaks a page.
 */
export function publicSecurityHeaders(mediaOrigin?: string): Record<string, string> {
  const imgSrc = ["'self'", 'data:', 'blob:', mediaOrigin ?? 'https:'];

  const policy = [
    "default-src 'self'",
    // Turnstile: the bot check on the report flow and on sign-up.
    "script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com",
    "style-src 'self' 'unsafe-inline'",
    `img-src ${imgSrc.join(' ')}`,
    "font-src 'self'",
    "connect-src 'self'",
    "frame-src https://challenges.cloudflare.com",
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
  ].join('; ');

  return { 'Content-Security-Policy': policy };
}
