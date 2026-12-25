/**
 * The accessibility gate (docs/09 §9).
 *
 * `09` §9 claimed for months that CI ran axe. It did not; nothing checked
 * accessibility at all, and a target nobody measures is not a target. This is
 * the first of the four checks that section promised, and the cheapest.
 *
 * It drives a production build in headless Chromium, because the two things
 * worth catching automatically cannot be caught any other way:
 *
 *   - Colour contrast, over FIVE palettes. A person can eyeball one palette.
 *     Nobody can hold 5 palettes x every component in their head, and the
 *     palettes are switched by an environment variable, so a regression in
 *     `aaba` would reach production without anyone having opened it. jsdom
 *     cannot do this at all: axe's colour-contrast rule needs real layout and
 *     a real cascade, and silently does nothing without them.
 *   - Whole-page structure — landmark order, heading sequence, duplicate
 *     labels across header, main and footer. These are composition faults and
 *     are invisible to a test that renders one component.
 *
 * Each page is loaded once. The full rule set runs against the default
 * palette; then `data-theme` is swapped on <html> and only the contrast rule
 * is re-run, which is the whole reason the palettes are a runtime attribute
 * rather than a build flag.
 *
 * WHAT THIS DOES NOT COVER, and why it must not be read as "the site is
 * accessible": no API runs in the web CI job, so the pages here are the ones
 * that render without one. The ward, municipality, person, evidence and issue
 * pages, and the staff screens behind a session, are not visited. Nor can axe
 * judge whether alternative text is any good, whether an order makes sense, or
 * whether a Nepali sentence reads naturally. It catches the mechanical half.
 * `09` §10's usability rounds are still the thing that finds the rest.
 */

import { spawn } from 'node:child_process';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import AxeBuilder from '@axe-core/playwright';
import { chromium } from 'playwright';

const PORT = Number(process.env.A11Y_PORT ?? 3210);
const BASE = `http://localhost:${PORT}`;
const PUBLIC_HOST = `localhost:${PORT}`;
const ADMIN_HOST = `admin.localhost:${PORT}`;

/** The palettes, from src/lib/theme.ts. Kept in step by a unit test. */
const THEMES = ['himal', 'sal', 'aaba', 'raat', 'kagaj'];

/**
 * WCAG 2.1 AA, which is what docs/09 §9 sets as the bar, plus axe's own
 * best-practice rules for the structural faults WCAG does not name directly.
 */
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'best-practice'];

/**
 * Every page that renders without an API, in both scripts where the content
 * differs by script rather than only by string — a Devanagari page sets
 * different fonts and line heights, so its contrast and spacing are not the
 * English page's.
 *
 * `status` is asserted, so this list doubles as a smoke test: a page that
 * starts returning 500 fails the gate rather than being quietly skipped. That
 * is not incidental. The report page returned 500 in production for a week
 * while passing every test and working under `next dev`, and this list is
 * what would have caught it.
 */
const PAGES = [
  { path: '/ne', name: 'home (ne)' },
  { path: '/en', name: 'home (en)' },
  { path: '/ne/search', name: 'search (ne)' },
  { path: '/ne/search?q=हिम', name: 'search results (ne)' },
  { path: '/ne/report', name: 'report, step 1 (ne)' },
  { path: '/en/report', name: 'report, step 1 (en)' },
  { path: '/ne/privacy', name: 'privacy (ne)' },
  { path: '/ne/sources', name: 'sources (ne)' },
  { path: '/ne/account/sign-in', name: 'sign in (ne)' },
  { path: '/en/account/sign-in', name: 'sign in (en)' },
  { path: '/ne/account/register', name: 'register (ne)' },
  { path: '/ne/account/forgot-password', name: 'forgot password (ne)' },
  { path: '/ne/account/wards', name: 'my wards, signed out (ne)' },
  { path: '/ne/account/reports', name: 'my reports, signed out (ne)' },
  { path: '/ne/account/settings', name: 'account settings, signed out (ne)' },
  /*
   * Both shapes of the corrections form (HW-E15-F01-T02): with a page, where
   * the municipality is already known and the chooser is not drawn, and
   * without one, where it is. They are different forms to a screen reader —
   * one has a required select the other does not — so one of them passing
   * says nothing about the other.
   */
  { path: '/ne/corrections?page=%2Fne%2Fward%2Fbagmati%2Fkathmandu%2Fhimal%2F4', name: 'report an error, page known (ne)' },
  { path: '/en/corrections', name: 'report an error, choosing a municipality (en)' },
  { path: '/ne/nothing-here', name: 'not found (ne)', status: 404 },
  { path: '/', name: 'staff sign in', host: ADMIN_HOST },
];

function log(line = '') {
  process.stdout.write(`${line}\n`);
}

/** Start the production server and wait for it to answer. */
async function serve() {
  // Resolved from this file, not from the working directory: CI runs it
  // through pnpm --filter, which does not promise where that is.
  const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
  const child = spawn(path.join(root, 'node_modules/.bin/next'), ['start', '-p', String(PORT)], {
    cwd: root,
    env: {
      ...process.env,
      // No API in the web CI job. The pages above are the ones that render
      // without one; a page that needs it is not in the list.
      API_INTERNAL_URL: process.env.API_INTERNAL_URL ?? 'http://127.0.0.1:1',
      NEXT_PUBLIC_SITE_URL: BASE,
      HW_ADMIN_HOST: ADMIN_HOST,
      /*
       * The middleware allows 120 page requests a minute per address, and
       * this gate is one address asking for every page in the site as fast as
       * it can: with `load` rather than `networkidle` it got through enough of
       * them to be told 429 on the last one. It is not here to test the
       * ceiling -- lib/__tests__/rate-limit.test.ts is -- so it asks the
       * server not to apply one.
       */
      HW_RATE_LIMIT_PER_MINUTE: '0',
    },
    stdio: ['ignore', 'pipe', 'pipe'],
  });

  const output = [];
  child.stdout.on('data', (d) => output.push(String(d)));
  child.stderr.on('data', (d) => output.push(String(d)));

  const deadline = Date.now() + 90_000;
  for (;;) {
    if (child.exitCode !== null) {
      throw new Error(`next start exited with ${child.exitCode}:\n${output.join('')}`);
    }
    try {
      await fetch(`${BASE}/ne`, { signal: AbortSignal.timeout(2_000) });
      return { child, output };
    } catch {
      if (Date.now() > deadline) {
        throw new Error(`next start did not answer within 90s:\n${output.join('')}`);
      }
      await new Promise((r) => setTimeout(r, 500));
    }
  }
}

/**
 * One axe result turned into something a person reading CI output can act on.
 *
 * axe's own per-node message is included, not just the selector: for a
 * contrast failure it carries the measured ratio and both colours, which is
 * the difference between "fix the contrast" and "3.98:1 against a required
 * 4.5:1, #6b3a5b on #ffffff" — the second can be fixed without opening a
 * browser.
 */
function describe(violation) {
  const where = violation.nodes
    .slice(0, 4)
    .map((node) => {
      const why = [...node.any, ...node.all, ...node.none]
        .map((check) => check.message)
        .filter(Boolean)
        .join('; ');

      return `        ${node.target.join(' ')}${why ? `\n          ${why}` : ''}`;
    })
    .join('\n');
  const more = violation.nodes.length > 4 ? `\n        ... and ${violation.nodes.length - 4} more` : '';

  return [
    `      ${violation.id} (${violation.impact ?? 'unknown'}) — ${violation.help}`,
    where + more,
    `        ${violation.helpUrl}`,
  ].join('\n');
}

async function main() {
  log('Starting the production server…');
  const server = await serve();

  /*
   * Inside its own try, because the server is already listening. A launch
   * that throws here -- a browser that was never downloaded, most likely --
   * used to escape the cleanup below and leave the server holding the port,
   * so the next run failed at page.goto with a timeout instead of saying what
   * was actually wrong.
   */
  let browser;

  try {
    browser = await chromium.launch({
      executablePath: process.env.A11Y_CHROMIUM || undefined,
      args: [
        '--no-sandbox',
        // The staff area is chosen by HOST, not by path: middleware rewrites
        // the admin host into /staff and 404s it everywhere else. Chromium
        // refuses a Host header set through extraHTTPHeaders, so the admin
        // host is resolved here instead, which also means the test does not
        // depend on what /etc/hosts happens to say on the runner.
        `--host-resolver-rules=MAP ${ADMIN_HOST.split(':')[0]} 127.0.0.1`,
      ],
    });
  } catch (error) {
    server.child.kill('SIGTERM');

    throw error;
  }

  /** Every failure found, so one run reports all of them rather than the first. */
  const failures = [];
  let checks = 0;

  try {
    for (const page of PAGES) {
      const host = page.host ?? PUBLIC_HOST;
      const expected = page.status ?? 200;
      const context = await browser.newContext({
        // The site is read on a phone far more often than on a desktop, and a
        // narrow viewport is where tap targets and wrapped text go wrong.
        viewport: { width: 390, height: 844 },
        // Buttons carry `transition-colors`, so swapping the palette animates
        // the colours and axe samples whatever is on screen mid-way: the first
        // run of this script reported ratios of 1.01 against colours that are
        // in no palette, which is a measurement artefact and not a fault. The
        // site already collapses every transition under prefers-reduced-motion
        // (globals.css), so asking for it here makes the reading settled and
        // deterministic through the site's own code rather than by injecting
        // stylesheets of our own.
        reducedMotion: 'reduce',
      });
      const tab = await context.newPage();
      const before = failures.length;

      /*
       * `load`, not `networkidle`.
       *
       * Every page carries the account area, and the account screens fetch
       * their own data on mount -- against an API this gate deliberately does
       * not run, because it checks the pages that render without one. Waiting
       * for the network to fall quiet is therefore waiting on requests that
       * are meant to fail, and it held: adding a seventeenth page to this list
       * made the one after it time out, with nothing pending on that page at
       * all, while each passed on its own. Playwright says the same of
       * networkidle in its own docs.
       *
       * What this gate reads is structure and colour, both of which are
       * settled once the document has loaded and one frame has passed -- and
       * the frame is already waited for below, before anything is measured.
       */
      const response = await tab.goto(`http://${host}${page.path}`, { waitUntil: 'load' });
      const status = response?.status() ?? 0;

      if (status !== expected) {
        failures.push(
          `  ${page.name} — http://${host}${page.path}\n      HTTP ${status}, expected ${expected}`,
        );
        await context.close();
        continue;
      }

      /*
       * The same smoke-test logic as the status assertion above, for the
       * other thing every one of these answers is supposed to carry.
       *
       * The v0.2 security review (HW-E01-F06-T01) found that the public site
       * had no Content-Security-Policy at all: `publicSecurityHeaders` was
       * written and `staffSecurityHeaders` was wired up, but only the admin
       * host ever reached the code that applied one. A policy that exists in
       * a module nobody calls is the failure this line catches, and it costs
       * one header read on a page this gate has already fetched.
       */
      if (!response?.headers()['content-security-policy']) {
        failures.push(
          `  ${page.name} — http://${host}${page.path}\n      no Content-Security-Policy header`,
        );
      }

      // One frame before the first reading too, for the same reason the
      // palette swaps below wait for one.
      await tab.evaluate(() => new Promise((r) => requestAnimationFrame(() => r(undefined))));

      const full = await new AxeBuilder({ page: tab }).withTags(TAGS).analyze();
      checks += 1;

      if (full.violations.length > 0) {
        failures.push(
          `  ${page.name} — ${page.path} (palette: himal, all rules)\n${full.violations.map(describe).join('\n')}`,
        );
      }

      for (const theme of THEMES) {
        await tab.evaluate((value) => {
          document.documentElement.dataset.theme = value;
        }, theme);

        // Belt and braces with reducedMotion: one frame for the cascade to
        // settle before anything is measured.
        await tab.evaluate(() => new Promise((r) => requestAnimationFrame(() => r(undefined))));

        const contrast = await new AxeBuilder({ page: tab }).withRules(['color-contrast']).analyze();
        checks += 1;

        if (contrast.violations.length > 0) {
          failures.push(
            `  ${page.name} — ${page.path} (palette: ${theme}, contrast)\n${contrast.violations.map(describe).join('\n')}`,
          );
        }
      }

      log(`  ${failures.length === before ? ' ok ' : 'FAIL'}  ${page.name}`);
      await context.close();
    }
  } finally {
    await browser.close();
    server.child.kill('SIGTERM');
  }

  log();

  if (failures.length > 0) {
    log(`axe found ${failures.length} failing page/palette combination(s):\n`);
    log(failures.join('\n\n'));
    log();
    log('Colour is fixed in src/styles/tokens.css, which is the only file holding one.');
    process.exitCode = 1;
    return;
  }

  log(`axe: ${checks} checks over ${PAGES.length} pages x ${THEMES.length} palettes, no violations.`);
}

await main();
