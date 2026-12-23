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
 * **Why this is not the nonce policy §19.3 writes down.** A per-request
 * nonce has to be generated per request, and asking Next.js for one turns
 * every page that uses it into a dynamically rendered page. Almost the whole
 * public site is prerendered today — the landing page, every municipality,
 * every ward, every report — and it is prerendered on purpose: those pages
 * are what Cloudflare caches at the edge, and the edge cache is what makes
 * the site usable on a phone on a slow connection outside Kathmandu. Trading
 * that for a nonce would cost every reader in the country something real to
 * buy a defence against an injection path this site does not have: React
 * escapes everything, there is no `dangerouslySetInnerHTML` anywhere in the
 * tree, and no screen renders HTML a citizen supplied.
 *
 * So script-src takes 'unsafe-inline' — Next.js streams its hydration data
 * in inline scripts, which without a nonce need it — and every other
 * directive is as tight as it goes. That is worth having on its own:
 * object-src and base-uri shut the two classic ways an injected tag escapes
 * a policy, form-action stops a planted form posting somewhere else,
 * connect-src stops a script talking to anywhere but this origin, and
 * frame-ancestors repeats X-Frame-Options for browsers that prefer it.
 *
 * Revisit when the public site is no longer mostly prerendered, or when
 * Cloudflare can stamp the nonce at the edge.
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
