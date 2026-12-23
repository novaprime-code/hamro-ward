import { NextResponse } from 'next/server';
import type { NextRequest } from 'next/server';

import { DEFAULT_LOCALE, isLocale } from '@/i18n/config';
import { publicSecurityHeaders, routeFor, staffSecurityHeaders } from '@/lib/host-routing';
import { clientAddress, createRateLimiter } from '@/lib/rate-limit';
import { adminHost } from '@/lib/site';

/**
 * Locale routing and the per-address request ceiling.
 *
 * Locale routing (HW-E07-F01-T01):
 *   /            -> /ne
 *   /ward/...    -> /ne/ward/...
 *   /en/ward/... -> unchanged
 *
 * Host routing for the staff dashboard (HW-E13-F02-T01, lib/host-routing.ts):
 * every page request to the admin host is rewritten into the /staff tree and
 * answered with a nonce CSP, noindex and no-store; a request for /staff on the
 * public host is a 404. HW_ADMIN_HOST is read per request, so one image serves
 * any environment (D-015).
 *
 * ---------------------------------------------------------------------------
 * Why the limit is here and not in Laravel
 *
 * The browser never talks to Laravel: server components fetch the API from
 * inside the container network (lib/api.ts), so every request Laravel sees
 * arrives from one address — the web container. An IP-keyed limiter there
 * would put every visitor in the country into a single bucket, and the first
 * busy minute would take the site down for all of them. Laravel keeps a
 * limiter as a backstop against a runaway loop or a direct hit; the real
 * per-visitor ceiling has to sit at the layer that can still see the visitor,
 * which is this one.
 *
 * Deliberately NOT forwarding the visitor's address on to the API instead:
 * reading request headers inside a server component makes the route dynamic,
 * which would switch off the ISR caching that currently shields the API from
 * almost all of this traffic. Losing that cache to gain a header would cost
 * far more than it buys.
 *
 * The counters are per-process and are lost on deploy, so this is a ceiling,
 * not an audit. The durable limit belongs at the reverse proxy.
 * ---------------------------------------------------------------------------
 */

const WINDOW_MS = 60_000;

/**
 * Generous for a person, tight for a script. A visitor reading a municipality
 * page and opening several wards makes a handful of requests a minute; this
 * allows two a second, sustained, before it says no.
 *
 * Read at module scope, which in middleware means once per deployment. There is
 * no per-request environment read here on purpose: the middleware runs on every
 * page view.
 */
const LIMIT = Number.parseInt(process.env.HW_RATE_LIMIT_PER_MINUTE ?? '120', 10);

const limiter = createRateLimiter({ limit: LIMIT, windowMs: WINDOW_MS });

export function middleware(request: NextRequest) {
  const address = clientAddress(request.headers.get('x-forwarded-for'));

  if (address !== null && LIMIT > 0) {
    const decision = limiter.check(address);

    if (!decision.allowed) {
      // Plain text, not a rendered page: rendering a styled 429 would cost the
      // work the limit exists to avoid.
      return new NextResponse('Too many requests. Please wait a moment.', {
        status: 429,
        headers: {
          'Retry-After': String(decision.retryAfterSeconds),
          'Content-Type': 'text/plain; charset=utf-8',
          // Never let a shared cache keep a 429 and serve it to someone else.
          'Cache-Control': 'no-store',
        },
      });
    }
  }

  const { pathname } = request.nextUrl;
  const route = routeFor(request.headers.get('host'), pathname, adminHost());

  if (route.kind === 'passthrough') {
    const response = NextResponse.next();

    applyHeaders(
      response,
      route.admin ? staffSecurityHeaders(nonce()) : publicSecurityHeaders(mediaOrigin()),
    );

    return response;
  }

  if (route.kind === 'staff') {
    const headers = staffSecurityHeaders(nonce(), process.env.NODE_ENV === 'development');
    const forwarded = new Headers(request.headers);

    // Next.js reads the policy from the REQUEST to put the nonce on its scripts.
    forwarded.set('Content-Security-Policy', headers['Content-Security-Policy']);

    const url = request.nextUrl.clone();
    url.pathname = route.pathname;

    return applyHeaders(NextResponse.rewrite(url, { request: { headers: forwarded } }), headers);
  }

  /*
   * Everything from here down is the public site, and every one of these
   * answers carries the public policy (06 §19.3). Before HW-E01-F06-T01 none
   * of them carried any: the headers above were reached only on the admin
   * host, so the site the public uses was the one without a
   * Content-Security-Policy. A redirect gets it too — the browser does not
   * render one, but a policy is cheaper to apply to every branch than to
   * remember which branches can be skipped.
   */
  const publicHeaders = publicSecurityHeaders(mediaOrigin());

  if (route.kind === 'not-found') {
    // The public site's own 404, in the default locale: the staff tree does
    // not exist here, and the page says so the way any missing page does.
    const url = request.nextUrl.clone();
    url.pathname = `/${DEFAULT_LOCALE}/_staff-not-here`;

    return applyHeaders(NextResponse.rewrite(url), publicHeaders);
  }

  const [, maybeLocale] = pathname.split('/');

  if (isLocale(maybeLocale)) {
    return applyHeaders(NextResponse.next(), publicHeaders);
  }

  const url = request.nextUrl.clone();
  url.pathname = `/${DEFAULT_LOCALE}${pathname === '/' ? '' : pathname}`;

  return applyHeaders(NextResponse.redirect(url), publicHeaders);
}

/**
 * The published photographs' bucket, for the policy's img-src.
 *
 * Read here rather than at module scope so that a deployment which sets it
 * after a build still gets it; middleware runs on the server, so this is an
 * ordinary environment variable and needs no NEXT_PUBLIC_ prefix.
 */
function mediaOrigin(): string | undefined {
  const origin = process.env.MEDIA_PUBLIC_ORIGIN?.trim();

  return origin === '' ? undefined : origin;
}

function nonce(): string {
  return btoa(crypto.randomUUID());
}

function applyHeaders(response: NextResponse, headers: Record<string, string>): NextResponse {
  for (const [name, value] of Object.entries(headers)) {
    response.headers.set(name, value);
  }

  return response;
}

export const config = {
  matcher: ['/((?!api|sanctum|_next|favicon.ico|robots.txt|sitemap.xml|.*\\..*).*)'],
};
