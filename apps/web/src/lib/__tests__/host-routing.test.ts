import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';

import { describe, expect, it } from 'vitest';

import { isAdminHost, publicSecurityHeaders, routeFor, staffSecurityHeaders } from '@/lib/host-routing';

const ADMIN = 'admin.hamroward.example';

describe('routeFor', () => {
  it('maps every admin-host page into the staff tree', () => {
    expect(routeFor(ADMIN, '/', ADMIN)).toEqual({ kind: 'staff', pathname: '/staff' });
    expect(routeFor(ADMIN, '/queue', ADMIN)).toEqual({ kind: 'staff', pathname: '/staff/queue' });
    expect(routeFor(ADMIN, '/staff/queue', ADMIN)).toEqual({ kind: 'staff', pathname: '/staff/queue' });
    // The moderation screens (HW-E14-F02) are linked without the prefix.
    expect(routeFor(ADMIN, '/moderation/4d3d431a', ADMIN)).toEqual({
      kind: 'staff',
      pathname: '/staff/moderation/4d3d431a',
    });
    expect(routeFor(ADMIN, '/moderation/4d3d431a/items/0193a1', ADMIN)).toEqual({
      kind: 'staff',
      pathname: '/staff/moderation/4d3d431a/items/0193a1',
    });
    expect(routeFor(ADMIN, '/audit/4d3d431a', ADMIN)).toEqual({ kind: 'staff', pathname: '/staff/audit/4d3d431a' });
  });

  it('never serves a public page on the admin host', () => {
    expect(routeFor(ADMIN, '/ne/ward/koshi/sunsari/koshara/1', ADMIN)).toEqual({
      kind: 'staff',
      pathname: '/staff/ne/ward/koshi/sunsari/koshara/1',
    });
  });

  it('returns 404 for staff routes on the public host', () => {
    expect(routeFor('hamroward.example', '/staff', ADMIN)).toEqual({ kind: 'not-found' });
    expect(routeFor('hamroward.example', '/staff/queue', ADMIN)).toEqual({ kind: 'not-found' });
    expect(routeFor('hamroward.example', '/staff/moderation/4d3d431a', ADMIN)).toEqual({ kind: 'not-found' });
    expect(routeFor('hamroward.example', '/staffing-news', ADMIN)).toEqual({ kind: 'public' });
    expect(routeFor('hamroward.example', '/ne', ADMIN)).toEqual({ kind: 'public' });
  });

  it('passes auth endpoints through on both hosts', () => {
    expect(routeFor(ADMIN, '/login', ADMIN)).toEqual({ kind: 'passthrough', admin: true });
    expect(routeFor('hamroward.example', '/two-factor-challenge', ADMIN)).toEqual({ kind: 'passthrough', admin: false });
    expect(routeFor('hamroward.example', '/user/password', ADMIN)).toEqual({ kind: 'passthrough', admin: false });
  });

  it('treats every host as public when no admin host is configured', () => {
    expect(routeFor(ADMIN, '/', null)).toEqual({ kind: 'public' });
    expect(routeFor(ADMIN, '/staff', '')).toEqual({ kind: 'not-found' });
  });
});

describe('isAdminHost', () => {
  it('compares the whole host, port included, ignoring case', () => {
    expect(isAdminHost('Admin.HamroWard.example', ADMIN)).toBe(true);
    expect(isAdminHost('admin.localhost:3000', 'admin.localhost:3000')).toBe(true);
    expect(isAdminHost('admin.localhost:3001', 'admin.localhost:3000')).toBe(false);
    expect(isAdminHost('evil-admin.hamroward.example', ADMIN)).toBe(false);
    expect(isAdminHost(null, ADMIN)).toBe(false);
  });
});

describe('staffSecurityHeaders', () => {
  it('sets a nonce CSP, noindex and no-store', () => {
    const headers = staffSecurityHeaders('abc123');

    expect(headers['Content-Security-Policy']).toContain("script-src 'self' 'nonce-abc123' 'strict-dynamic'");
    expect(headers['Content-Security-Policy']).toContain("frame-ancestors 'none'");
    expect(headers['Content-Security-Policy']).not.toContain('unsafe-eval');
    expect(headers['X-Robots-Tag']).toBe('noindex, nofollow');
    expect(headers['Cache-Control']).toBe('no-store');
  });

  it('allows eval only in development', () => {
    expect(staffSecurityHeaders('n', true)['Content-Security-Policy']).toContain("'unsafe-eval'");
  });
});

describe('publicSecurityHeaders', () => {
  it('shuts the directives an injected tag would reach for', () => {
    const policy = publicSecurityHeaders()['Content-Security-Policy'];

    // The four that are worth having without a nonce: a <base> tag cannot
    // repoint relative URLs, an <object> cannot run a plugin, a planted form
    // cannot post elsewhere, and a script cannot call anywhere but here.
    expect(policy).toContain("base-uri 'none'");
    expect(policy).toContain("object-src 'none'");
    expect(policy).toContain("form-action 'self'");
    expect(policy).toContain("connect-src 'self'");
    expect(policy).toContain("frame-ancestors 'none'");
  });

  it('lets the bot check load and frame itself, and nothing else', () => {
    const policy = publicSecurityHeaders()['Content-Security-Policy'];

    // Turnstile is on the report flow and on sign-up; without these two the
    // bot check silently fails to appear and nobody can file a report.
    expect(policy).toContain('script-src');
    expect(policy).toContain('https://challenges.cloudflare.com');
    expect(policy).toContain('frame-src https://challenges.cloudflare.com');
  });

  it('narrows img-src to the photograph bucket when the deployment names one', () => {
    expect(publicSecurityHeaders('https://media.hamroward.org')['Content-Security-Policy']).toContain(
      "img-src 'self' data: blob: https://media.hamroward.org",
    );
  });

  it('falls back to https: rather than blanking every photograph', () => {
    // A deployment that has not set MEDIA_PUBLIC_ORIGIN should get a loose
    // img-src, not a site where the pictures silently do not load.
    expect(publicSecurityHeaders()['Content-Security-Policy']).toContain("img-src 'self' data: blob: https:");
  });

  it('does not tell the public site not to be indexed or cached', () => {
    // The counterpart of the staff policy: these pages are meant to be found
    // in a search engine and kept in Cloudflare's cache.
    const headers = publicSecurityHeaders();

    expect(headers['X-Robots-Tag']).toBeUndefined();
    expect(headers['Cache-Control']).toBeUndefined();
  });

  /*
   * `HW-E02-F07-T01` measured what a nonce does here, and it is not the trade
   * `D-091` assumed. Next.js stamps the nonce from the request policy but does
   * not take the page out of the ISR cache for it, so the first reader gets
   * HTML whose scripts carry nonce A and every reader after is served that
   * same cached HTML under a header naming nonce B. Measured: a cached
   * `/ne/sources` answered `x-nextjs-cache: HIT` with all 22 script tags on
   * the stale nonce, Chromium refused ten scripts, and the page never
   * hydrated (`D-131`).
   *
   * So this is not a style rule. Until the nonce can be stamped after the
   * cache — an edge worker this project does not have — adding one to the
   * public policy ships a public site with no working JavaScript for everyone
   * but the first visitor, and it looks fine on the machine of whoever added
   * it.
   */
  it('carries no nonce, which would go stale in the cache and block every script', () => {
    const policy = publicSecurityHeaders()['Content-Security-Policy'];

    expect(policy).not.toContain('nonce-');
    // 'strict-dynamic' ignores 'unsafe-inline', so it breaks the same way.
    expect(policy).not.toContain('strict-dynamic');
    expect(policy).toContain("script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com");
  });
});

/*
 * The reason `'unsafe-inline'` above is an acceptable risk, kept true.
 *
 * The v0.2 review accepted it because no public screen renders HTML a citizen
 * supplied: React escapes everything and nothing in the tree uses
 * `dangerouslySetInnerHTML`. That is a statement about today's code, and the
 * policy cannot notice the day it stops being true — so this does.
 */
describe('the premise under the public policy', () => {
  function sourceFiles(dir: string): string[] {
    return readdirSync(dir).flatMap((entry) => {
      const path = join(dir, entry);

      if (statSync(path).isDirectory()) {
        return entry === '__tests__' ? [] : sourceFiles(path);
      }

      return /\.tsx?$/.test(path) && !/\.test\.tsx?$/.test(path) ? [path] : [];
    });
  }

  it('renders no HTML it was handed, anywhere a citizen can reach', () => {
    /*
     * The prop as it is written in code — `dangerouslySetInnerHTML={` or, in
     * an object, `dangerouslySetInnerHTML:`. Matching the bare word would
     * count the paragraph in `host-routing.ts` that explains why there is
     * none, and a check that fails on its own explanation teaches people to
     * delete it.
     */
    const used = /dangerouslySetInnerHTML\s*[={:]/;
    const offenders = sourceFiles('src').filter((path) => used.test(readFileSync(path, 'utf8')));

    // If this fails, the choice is a nonce stamped at the edge or a very good
    // reason, not a deleted assertion: see `06` §19.3 and `D-131`.
    expect(offenders).toEqual([]);
  });

  it('is looking at real files, so the check above cannot pass by finding nothing', () => {
    expect(sourceFiles('src').length).toBeGreaterThan(50);
  });
});
