/**
 * The page-weight gate (docs/09 §9).
 *
 * `09` §9 promised four checks. axe exists (`D-074`); these are the other
 * three's measurable half: how many bytes a page actually costs the phone
 * loading it. Until now the JS figure was "read it off `next build` by hand"
 * and the font figure was a number in a table that nobody measured and that
 * had never been true — the section says so honestly, which is better than
 * repeating it, but an unmeasured target still cannot stop a regression.
 *
 * It measures the real thing rather than the build manifest. A route's
 * "first load JS" is what Next can tell you statically; what a person on a
 * mid-range Android pays is every byte the page asks for, and the two differ
 * in both directions — a static chunk nothing imports is never fetched, while
 * a font subset the page triggers on its first Devanagari glyph never appears
 * in a route's JS total at all. A browser asking for the page is the only
 * thing that knows.
 *
 * WHY BOTH SCRIPTS. The Devanagari subsets are the heaviest thing the site
 * serves, and they are fetched only when a page uses a character from them.
 * An English page therefore costs a fraction of a Nepali one, and measuring
 * only one of them would miss the whole question. The reason this project
 * cares is in docs/01: the people this is for are largely on mid-range
 * Android over mobile data, and page weight is an accessibility property
 * before it is a performance one.
 *
 * WHAT THE BUDGETS ARE. Today's measurements, rounded up with a little room
 * (BUDGETS below). That is deliberate and it is not a target: nobody has
 * decided what the site ought to weigh, and inventing a number here would be
 * repeating the mistake §9 just corrected. A ratchet set at today's reality
 * cannot say "this is light enough", but it can say "this got heavier", which
 * is the regression nobody was catching. When the owner chooses real targets
 * they go in the same place.
 *
 * Calibrate against the Next the lockfile pins, not whatever `node_modules`
 * happens to hold: Next 16 serves about 28 KB more JavaScript per page than
 * Next 15 did, which is more than the headroom in any budget here. A stale
 * install is how this gate was first calibrated 30 KB too tight.
 *
 * The font ceiling is set by a Nepali page, which uses all four subsets and
 * costs 441 KB. An English page costs 189 KB here and 71 KB on a device with
 * its own Devanagari, so it is nowhere near the ceiling — a per-page budget
 * would catch an English regression that this one would not, and is the
 * obvious next turn of the ratchet once the owner has a target.
 *
 * It prints every page's bytes by kind whether or not anything failed, so the
 * decision §3.2 is waiting on — whether 370 KB of variable-weight Devanagari
 * has to come down to static weights — has a measurement to start from.
 */

import { spawn } from 'node:child_process';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import { chromium } from 'playwright';

const PORT = Number(process.env.WEIGHT_PORT ?? 3211);
const BASE = `http://localhost:${PORT}`;
const PUBLIC_HOST = `localhost:${PORT}`;
const ADMIN_HOST = `admin.localhost:${PORT}`;

/**
 * The budgets, in kilobytes of transferred bytes, by page.
 *
 * `js` and `font` are separate because they move for different reasons and
 * have different levers: JS grows when a dependency or a component does, and
 * fonts only when the typeface configuration changes. One combined number
 * would let a font win hide a JS regression.
 *
 * `total` catches what the two miss — an image, a stylesheet, the document
 * itself — so a page cannot grow unmeasured in a third place.
 */
const BUDGETS = {
  js: 210,
  font: 450,
  total: 700,
};

/**
 * The pages to weigh: the heaviest of each shape rather than all of them.
 *
 * This list is deliberately shorter than the accessibility gate's. Every page
 * shares the same chunk and the same fonts, so weighing twenty of them
 * measures the same bytes twenty times; what is worth watching is the
 * heaviest route (report, which carries the whole flow), a prose page as the
 * light end, and one page in each script so the Devanagari subsets are
 * accounted for.
 */
const PAGES = [
  { path: '/ne/report', name: 'report, step 1 (ne)' },
  { path: '/en/report', name: 'report, step 1 (en)' },
  { path: '/ne', name: 'home (ne)' },
  { path: '/ne/privacy', name: 'privacy, prose only (ne)' },
  { path: '/ne/account/sign-in', name: 'sign in (ne)' },
];

function log(line = '') {
  process.stdout.write(`${line}\n`);
}

const kb = (bytes) => Math.round((bytes / 1024) * 10) / 10;

/** Start the production server and wait for it to answer. */
async function serve() {
  const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
  const child = spawn(path.join(root, 'node_modules/.bin/next'), ['start', '-p', String(PORT)], {
    cwd: root,
    env: {
      ...process.env,
      // As with the accessibility gate: no API runs in the web CI job, so the
      // pages here are the ones that render without one.
      API_INTERNAL_URL: process.env.API_INTERNAL_URL ?? 'http://127.0.0.1:1',
      NEXT_PUBLIC_SITE_URL: BASE,
      HW_ADMIN_HOST: ADMIN_HOST,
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
 * What one page costs, by kind.
 *
 * ENCODED bytes, read from the devtools protocol rather than from the
 * response body. This is the one measurement detail that decides whether the
 * number means anything: `response.body()` hands back the *decoded* body, and
 * JavaScript is served compressed, so weighing bodies reports roughly four
 * times what the phone actually downloads. `encodedDataLength` is what crossed
 * the wire, headers included, which is what a person on mobile data pays for.
 * Fonts are woff2 and already compressed, so for them the two are within a
 * few bytes of each other — which is exactly why weighing bodies looks
 * plausible until you check it against a known figure.
 *
 * Each page gets a fresh context, so it is weighed as a first visit: nothing
 * is served from cache, which is the pessimistic and the relevant reading.
 */
async function weigh(browser, page) {
  const context = await browser.newContext({
    // A mid-range Android, which is docs/01's reader rather than a desktop.
    viewport: { width: 390, height: 844 },
    reducedMotion: 'reduce',
  });

  const bytes = { js: 0, font: 0, css: 0, image: 0, document: 0, other: 0 };
  const tab = await context.newPage();

  /*
   * Kind comes from the request, size from the response: devtools reports
   * them in separate events, tied together by requestId. A request that never
   * finishes — the account area's calls to the API this gate does not run —
   * simply never gets a size, and costs the page nothing.
   */
  const kinds = new Map();
  const cdp = await context.newCDPSession(tab);

  await cdp.send('Network.enable');

  cdp.on('Network.responseReceived', (event) => {
    const type = (event.response.mimeType ?? '').split(';')[0];
    const url = event.response.url;

    if (type.includes('javascript')) {
      kinds.set(event.requestId, 'js');
    } else if (type.startsWith('font/') || url.endsWith('.woff2') || url.endsWith('.woff')) {
      kinds.set(event.requestId, 'font');
    } else if (type.includes('css')) {
      kinds.set(event.requestId, 'css');
    } else if (type.startsWith('image/')) {
      kinds.set(event.requestId, 'image');
    } else if (type.includes('html')) {
      kinds.set(event.requestId, 'document');
    } else {
      kinds.set(event.requestId, 'other');
    }
  });

  cdp.on('Network.loadingFinished', (event) => {
    const kind = kinds.get(event.requestId);

    if (kind !== undefined) {
      bytes[kind] += event.encodedDataLength;
    }
  });

  // PUBLIC_HOST and ADMIN_HOST already carry the port.
  const host = page.host ?? PUBLIC_HOST;
  const response = await tab.goto(`http://${host}${page.path}`, { waitUntil: 'load', timeout: 60_000 });

  const status = response?.status() ?? 0;

  /*
   * The fonts are `display: swap` and are fetched as the text they cover is
   * laid out, which can land just after `load`. Waiting for the network to
   * fall quiet is not an option here for the reason §9.1 gives — the account
   * area's own requests are meant to fail and never settle — so this waits
   * for the document's fonts to be ready instead, which is the same promise
   * without the API in it.
   */
  await tab.evaluate(() => document.fonts.ready);
  await tab.waitForTimeout(500);

  await context.close();

  const total = Object.values(bytes).reduce((sum, n) => sum + n, 0);

  return { status, bytes, total };
}

async function main() {
  log('Starting the production server…');
  const server = await serve();

  let failures = 0;

  try {
    const browser = await chromium.launch({
      args: ['--no-sandbox'],
      ...(process.env.A11Y_CHROMIUM ? { executablePath: process.env.A11Y_CHROMIUM } : {}),
    });

    try {
      log('');
      log(`  ${'page'.padEnd(38)} ${'js'.padStart(8)} ${'font'.padStart(8)} ${'other'.padStart(8)} ${'total'.padStart(9)}`);
      log(`  ${'-'.repeat(38)} ${'-'.repeat(8)} ${'-'.repeat(8)} ${'-'.repeat(8)} ${'-'.repeat(9)}`);

      for (const page of PAGES) {
        const { status, bytes, total } = await weigh(browser, page);
        const other = bytes.css + bytes.image + bytes.document + bytes.other;

        const over = [];

        if (status !== (page.status ?? 200)) {
          over.push(`answered ${status}, expected ${page.status ?? 200}`);
        }
        if (kb(bytes.js) > BUDGETS.js) {
          over.push(`JS ${kb(bytes.js)} KB over the ${BUDGETS.js} KB budget`);
        }
        if (kb(bytes.font) > BUDGETS.font) {
          over.push(`fonts ${kb(bytes.font)} KB over the ${BUDGETS.font} KB budget`);
        }
        if (kb(total) > BUDGETS.total) {
          over.push(`${kb(total)} KB in total, over the ${BUDGETS.total} KB budget`);
        }

        log(
          `  ${(over.length === 0 ? '  ' : '! ') + page.name.padEnd(36)} ${String(kb(bytes.js)).padStart(8)} ${String(
            kb(bytes.font),
          ).padStart(8)} ${String(kb(other)).padStart(8)} ${String(kb(total)).padStart(9)}`,
        );

        for (const line of over) {
          failures += 1;
          log(`      ${line}`);
        }
      }

      log();
      log(`  Budgets: JS ${BUDGETS.js} KB, fonts ${BUDGETS.font} KB, ${BUDGETS.total} KB in total, per page.`);
      log('  Transferred bytes on a first visit at a 390px viewport. These are a');
      log('  ratchet set at what the site weighed when the gate was written, not a');
      log('  target anybody has chosen — see docs/09 §9.');
    } finally {
      await browser.close();
    }
  } finally {
    server.child.kill('SIGTERM');
  }

  log();

  if (failures > 0) {
    log(`weight: ${failures} page${failures === 1 ? '' : 's'} over budget.`);
    process.exitCode = 1;

    return;
  }

  log(`weight: ${PAGES.length} pages, all inside budget.`);
}

await main();
